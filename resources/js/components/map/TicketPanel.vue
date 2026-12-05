<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    GAMAS_COLOR,
    KIND_COLORS,
    incidentMatches,
    kindLabels,
    onSiteFor,
    stageLabels,
    stageSvg,
    statusRank,
    ticketAge,
    ticketFilterActive,
    ticketMatches,
    emptyTicketFilter,
    type TicketFilter,
} from '@/lib/tickets';
import type { LiveIncident, LiveTicket, LiveTickets, TicketStage } from '@/types';
import { LoaderCircle, MapPinCheck, MapPinOff, RefreshCw, TriangleAlert, X } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    data: LiveTickets | null;
    loading: boolean;
    /** Repaints the "x mnt lalu" ages. */
    now: number;
}>();

/** Shared with the map: what is hidden here is hidden there too. */
const filter = defineModel<TicketFilter>('filter', { required: true });

const emit = defineEmits<{
    open: [number: string];
    refresh: [];
    close: [];
}>();

const STAGES: TicketStage[] = ['cs', 'noc', 'teknisi', 'pending'];
type Sort = 'status' | 'baru' | 'lama';
const SORT_KEY = 'tickets.sort';
const sort = ref<Sort>(readSort());

function readSort(): Sort {
    try {
        const saved = localStorage.getItem(SORT_KEY);
        return saved === 'baru' || saved === 'lama' ? saved : 'status';
    } catch {
        return 'status';
    }
}
function setSort(value: Sort) {
    sort.value = value;
    try {
        localStorage.setItem(SORT_KEY, value);
    } catch {
        // Private window: the choice just isn't remembered.
    }
}

const tickets = computed(() => props.data?.tickets ?? []);
const count = (pick: (t: LiveTicket) => boolean) => tickets.value.filter(pick).length;

/** Statuses present now, in Ticketing's workflow order, with how many tickets each. */
const statuses = computed(() => {
    const seen = new Map<string, { status: string; label: string; count: number }>();
    for (const t of tickets.value) {
        const s = seen.get(t.status) ?? { status: t.status, label: t.status_label, count: 0 };
        s.count++;
        seen.set(t.status, s);
    }
    return [...seen.values()].sort((a, b) => statusRank(a.status) - statusRank(b.status));
});

const byTime = (a: LiveTicket, b: LiveTicket) => (a.created_at ?? '').localeCompare(b.created_at ?? '');
const compare = (a: LiveTicket, b: LiveTicket) => {
    if (sort.value === 'baru') return byTime(b, a);
    if (sort.value === 'lama') return byTime(a, b);
    // Workflow order; within a status the crew on site first, then high priority, then the oldest.
    return (
        statusRank(a.status) - statusRank(b.status) ||
        Number(b.on_site) - Number(a.on_site) ||
        Number(b.priority === 'TINGGI') - Number(a.priority === 'TINGGI') ||
        byTime(a, b)
    );
};

const groups = computed(() =>
    (['GANGGUAN', 'PSB'] as const)
        .filter((kind) => !filter.value.kind || filter.value.kind === kind)
        .map((kind) => ({ kind, items: tickets.value.filter((t) => t.kind === kind && ticketMatches(t, filter.value)).sort(compare) })),
);
const incidents = computed<LiveIncident[]>(() => (props.data?.incidents ?? []).filter((g) => incidentMatches(g, filter.value)));
const shown = computed(() => groups.value.reduce((n, g) => n + g.items.length, 0));

const set = (patch: Partial<TicketFilter>) => (filter.value = { ...filter.value, ...patch });

const updatedAt = computed(() =>
    props.data?.fetched_at ? new Date(props.data.fetched_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : null,
);
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="flex items-center justify-between gap-2">
            <div>
                <h2 class="text-lg font-semibold">Tiket berjalan</h2>
                <p class="text-xs text-muted-foreground">
                    <template v-if="updatedAt">Diperbarui {{ updatedAt }} · otomatis tiap menit</template>
                    <template v-else-if="loading">Memuat…</template>
                </p>
            </div>
            <div class="flex">
                <Button variant="ghost" size="icon" title="Muat ulang" :disabled="loading" @click="emit('refresh')">
                    <LoaderCircle v-if="loading" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" />
                </Button>
                <Button variant="ghost" size="icon" title="Tutup" @click="emit('close')"><X class="size-4" /></Button>
            </div>
        </div>

        <p v-if="data && !data.configured" class="rounded-md bg-muted p-3 text-sm text-muted-foreground">
            Token API Ticketing belum diatur, jadi tiket belum bisa ditampilkan.
        </p>

        <template v-else-if="data">
            <p
                v-if="data.stale"
                role="alert"
                class="flex gap-2 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
            >
                <TriangleAlert class="size-4 shrink-0" />
                <span>{{ data.error ?? 'Ticketing tidak bisa dihubungi.' }} Data di bawah dari pengambilan terakhir yang berhasil.</span>
            </p>

            <!-- Filters apply to the map as well. Stage chips double as the legend of the icons. -->
            <div class="flex flex-wrap gap-1.5">
                <button
                    type="button"
                    class="rounded-full border px-2.5 py-1 text-xs"
                    :class="!filter.stage ? 'border-foreground bg-foreground text-background' : 'hover:bg-muted'"
                    @click="set({ stage: null })"
                >
                    Semua {{ tickets.length }}
                </button>
                <button
                    v-for="s in STAGES"
                    :key="s"
                    type="button"
                    class="inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs"
                    :class="filter.stage === s ? 'border-foreground bg-foreground text-background' : 'hover:bg-muted'"
                    @click="set({ stage: filter.stage === s ? null : s })"
                >
                    <span v-html="stageSvg(s, 13)" />{{ stageLabels[s] }} {{ count((t) => t.stage === s) }}
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs"
                    :class="
                        filter.onSite
                            ? 'border-green-700 bg-green-700 text-white'
                            : 'border-green-600/50 text-green-700 hover:bg-green-50 dark:text-green-400 dark:hover:bg-green-950'
                    "
                    title="Teknisi sudah menekan Mulai Perbaikan di Ticketing"
                    @click="set({ onSite: !filter.onSite })"
                >
                    <MapPinCheck class="size-3.5" /> Di lokasi {{ count((t) => t.on_site) }}
                </button>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <NativeSelect
                    :model-value="filter.status ?? ''"
                    class="h-9"
                    aria-label="Status tiket"
                    @update:model-value="(v) => set({ status: v ? String(v) : null })"
                >
                    <option value="">Semua status</option>
                    <option v-for="s in statuses" :key="s.status" :value="s.status">{{ s.label }} ({{ s.count }})</option>
                </NativeSelect>
                <NativeSelect
                    :model-value="filter.kind ?? ''"
                    class="h-9"
                    aria-label="Jenis tiket"
                    @update:model-value="(v) => set({ kind: v === 'GANGGUAN' || v === 'PSB' ? v : null })"
                >
                    <option value="">Gangguan &amp; PSB</option>
                    <option value="GANGGUAN">Gangguan ({{ count((t) => t.kind === 'GANGGUAN') }})</option>
                    <option value="PSB">PSB ({{ count((t) => t.kind === 'PSB') }})</option>
                </NativeSelect>
                <Input
                    :model-value="filter.q"
                    type="search"
                    class="col-span-2 h-9"
                    placeholder="Cari nomor, pelanggan, teknisi, ODP…"
                    aria-label="Cari tiket"
                    @update:model-value="(v) => set({ q: String(v) })"
                />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                <span v-if="ticketFilterActive(filter)">
                    {{ shown }} dari {{ tickets.length }} tiket tampil di daftar dan peta ·
                    <button type="button" class="font-medium text-foreground underline" @click="filter = emptyTicketFilter()">Hapus filter</button>
                </span>
                <span v-else>{{ tickets.length }} tiket</span>
                <label class="inline-flex items-center gap-1.5">
                    Urutkan
                    <select
                        :value="sort"
                        class="rounded border bg-background px-1 py-0.5 text-xs text-foreground"
                        @change="setSort(($event.target as HTMLSelectElement).value as Sort)"
                    >
                        <option value="status">Status (alur)</option>
                        <option value="baru">Terbaru</option>
                        <option value="lama">Terlama</option>
                    </select>
                </label>
            </div>

            <div class="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                <span class="inline-flex items-center gap-1"
                    ><span class="size-2.5 rounded-full" :style="{ background: KIND_COLORS.GANGGUAN }" />Gangguan</span
                >
                <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-full" :style="{ background: KIND_COLORS.PSB }" />PSB</span>
                <span class="inline-flex items-center gap-1"
                    ><span class="size-2.5 rounded-full border-2 border-dashed border-current" />Antrian</span
                >
                <span class="inline-flex items-center gap-1"><span class="size-2.5" :style="{ background: GAMAS_COLOR }" />Gamas</span>
                <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-full bg-green-600" />Teknisi di lokasi</span>
            </div>

            <!-- Gamas -->
            <section v-if="incidents.length">
                <h3 class="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Gamas {{ incidents.length }}</h3>
                <ul class="divide-y rounded-md border">
                    <li v-for="g in incidents" :key="g.number">
                        <button
                            type="button"
                            class="flex w-full items-start gap-2 p-2 text-left text-sm hover:bg-muted disabled:cursor-default disabled:hover:bg-transparent"
                            :disabled="g.lat === null"
                            @click="emit('open', g.number)"
                        >
                            <span
                                class="mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded text-white"
                                :style="{ background: GAMAS_COLOR }"
                                v-html="stageSvg('gamas', 13)"
                            />
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium wrap-anywhere">{{ g.title }}</span>
                                <span class="block text-xs text-muted-foreground">
                                    <span v-if="g.on_site" class="mr-1 font-medium text-green-700 dark:text-green-400"
                                        >{{ onSiteFor(g.on_site_since, now) }} ·</span
                                    >
                                    {{ g.number }} · {{ g.status_label }} · {{ g.ticket_count }} tiket<template v-if="g.technicians.length">
                                        · {{ g.technicians.join(', ') }}</template
                                    >
                                </span>
                            </span>
                            <MapPinOff v-if="g.lat === null" class="mt-1 size-3.5 shrink-0 text-muted-foreground" aria-label="Tanpa lokasi" />
                        </button>
                    </li>
                </ul>
            </section>

            <section v-for="group in groups" :key="group.kind">
                <h3 class="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    {{ kindLabels[group.kind] }} {{ group.items.length }}
                </h3>
                <p v-if="!group.items.length" class="rounded-md border border-dashed p-2 text-center text-xs text-muted-foreground">Tidak ada.</p>
                <ul v-else class="divide-y rounded-md border">
                    <li v-for="t in group.items" :key="t.number">
                        <button
                            type="button"
                            class="flex w-full items-start gap-2 p-2 text-left text-sm hover:bg-muted disabled:cursor-default disabled:hover:bg-transparent"
                            :disabled="t.lat === null"
                            :title="t.lat === null ? 'Tiket ini tidak punya lokasi' : 'Tampilkan di peta'"
                            @click="emit('open', t.number)"
                        >
                            <span
                                class="mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded-full"
                                :class="t.queued ? 'border-2 border-dashed bg-background' : 'text-white'"
                                :style="
                                    t.queued ? { borderColor: KIND_COLORS[t.kind], color: KIND_COLORS[t.kind] } : { background: KIND_COLORS[t.kind] }
                                "
                                v-html="stageSvg(t.stage, 13)"
                            />
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-baseline gap-x-1.5">
                                    <span class="font-medium wrap-anywhere">{{ t.customer_name ?? 'Tanpa nama' }}</span>
                                    <span
                                        v-if="t.priority === 'TINGGI'"
                                        class="rounded bg-red-100 px-1 text-[10px] font-semibold text-red-700 dark:bg-red-950 dark:text-red-300"
                                        >TINGGI</span
                                    >
                                </span>
                                <span class="block text-xs" :style="{ color: KIND_COLORS[t.kind] }">{{ t.status_label }}</span>
                                <span v-if="t.on_site" class="inline-flex items-center gap-1 text-xs font-medium text-green-700 dark:text-green-400"
                                    ><MapPinCheck class="size-3.5" />{{ onSiteFor(t.on_site_since, now) }}</span
                                >
                                <span class="block text-xs wrap-anywhere text-muted-foreground">
                                    {{ t.number }}<template v-if="t.odp"> · {{ t.odp }}{{ t.port ? ` port ${t.port}` : '' }}</template
                                    ><template v-if="t.technicians.length"> · {{ t.technicians.join(', ') }}</template> ·
                                    {{ ticketAge(t.created_at, now) }}
                                </span>
                            </span>
                            <MapPinOff v-if="t.lat === null" class="mt-1 size-3.5 shrink-0 text-muted-foreground" aria-label="Tanpa lokasi" />
                        </button>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
