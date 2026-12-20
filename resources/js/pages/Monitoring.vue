<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import OnuMonitor from '@/components/monitoring/OnuMonitor.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLiveTickets } from '@/composables/useLiveTickets';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    GAMAS_COLOR,
    KIND_COLORS,
    compareTickets,
    emptyTicketFilter,
    incidentMatches,
    isLate,
    kindLabels,
    LATE_HOURS,
    onSiteFor,
    presentStatuses,
    readTicketSort,
    saveTicketSort,
    stageLabels,
    stageSvg,
    ticketAge,
    ticketFilterActive,
    ticketMatches,
    type TicketFilter,
    type TicketSort,
} from '@/lib/tickets';
import type { BreadcrumbItem, LiveTicket, TicketStage } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { Columns3, LoaderCircle, MapPin, MapPinCheck, Maximize, Minimize, RefreshCw, Router, Rows3, Ticket, TriangleAlert } from '@lucide/vue';
import { useFullscreen } from '@vueuse/core';
import { computed, ref } from 'vue';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Monitoring', href: '/monitoring' }];

// ---- Section: tickets or ONUs, kept in the URL (?tab=onu) so a link or reload opens the same one.
type Section = 'tiket' | 'onu';
const section = ref<Section>(new URLSearchParams(window.location.search).get('tab') === 'onu' ? 'onu' : 'tiket');
function setSection(value: Section) {
    section.value = value;
    const url = new URL(window.location.href);
    if (value === 'onu') url.searchParams.set('tab', 'onu');
    else url.searchParams.delete('tab');
    window.history.replaceState(window.history.state, '', url);
    if (value === 'tiket') refreshIfOld();
}

// Tickets are only polled while their section is open.
const { data, loading, now, load, refreshIfOld } = useLiveTickets(() => section.value === 'tiket');

// ---- Filters: the shared ones of the map panel, plus two quick ones from the summary tiles.
const filter = ref<TicketFilter>(emptyTicketFilter());
const urgentOnly = ref(false);
const lateOnly = ref(false);
const set = (patch: Partial<TicketFilter>) => (filter.value = { ...filter.value, ...patch });
const filtered = computed(() => ticketFilterActive(filter.value) || urgentOnly.value || lateOnly.value);
function clearFilters() {
    filter.value = emptyTicketFilter();
    urgentOnly.value = false;
    lateOnly.value = false;
}

// ---- View and order, remembered per browser.
type View = 'papan' | 'tabel';
const VIEW_KEY = 'monitoring.view';
const view = ref<View>(readView());
function readView(): View {
    try {
        return localStorage.getItem(VIEW_KEY) === 'tabel' ? 'tabel' : 'papan';
    } catch {
        return 'papan';
    }
}
function setView(value: View) {
    view.value = value;
    try {
        localStorage.setItem(VIEW_KEY, value);
    } catch {
        // Private window: the choice just isn't remembered.
    }
}
const sort = ref<TicketSort>(readTicketSort());
function setSort(value: TicketSort) {
    sort.value = value;
    saveTicketSort(value);
}

// Full screen for the NOC wall monitor.
const root = ref<HTMLElement | null>(null);
const { isFullscreen, isSupported: canFullscreen, toggle: toggleFullscreen } = useFullscreen(root);

// ---- Data
const tickets = computed(() => data.value?.tickets ?? []);
const count = (pick: (t: LiveTicket) => boolean) => tickets.value.filter(pick).length;
const statuses = computed(() => presentStatuses(tickets.value));

const shown = computed(() =>
    tickets.value
        .filter((t) => ticketMatches(t, filter.value) && (!urgentOnly.value || t.priority === 'TINGGI') && (!lateOnly.value || isLate(t, now.value)))
        .sort(compareTickets(sort.value)),
);
const incidents = computed(() => (data.value?.incidents ?? []).filter((g) => incidentMatches(g, filter.value)));
const odpAlerts = computed(() => data.value?.odp_alerts ?? []);

const tiles = computed(() => [
    { key: 'all', label: 'Tiket berjalan', value: tickets.value.length, active: !filtered.value, toggle: clearFilters },
    {
        key: 'gangguan',
        label: 'Gangguan',
        value: count((t) => t.kind === 'GANGGUAN'),
        color: KIND_COLORS.GANGGUAN,
        active: filter.value.kind === 'GANGGUAN',
        toggle: () => set({ kind: filter.value.kind === 'GANGGUAN' ? null : 'GANGGUAN' }),
    },
    {
        key: 'psb',
        label: 'PSB',
        value: count((t) => t.kind === 'PSB'),
        color: KIND_COLORS.PSB,
        active: filter.value.kind === 'PSB',
        toggle: () => set({ kind: filter.value.kind === 'PSB' ? null : 'PSB' }),
    },
    {
        key: 'gamas',
        label: 'Gamas aktif',
        value: data.value?.incidents.length ?? 0,
        color: GAMAS_COLOR,
        active: filter.value.stage === 'gamas',
        toggle: () => set({ stage: filter.value.stage === 'gamas' ? null : 'gamas' }),
    },
    {
        key: 'onsite',
        label: 'Teknisi di lokasi',
        value: count((t) => t.on_site),
        color: '#16a34a',
        active: filter.value.onSite,
        toggle: () => set({ onSite: !filter.value.onSite }),
    },
    {
        key: 'urgent',
        label: 'Prioritas tinggi',
        value: count((t) => t.priority === 'TINGGI'),
        color: '#b91c1c',
        active: urgentOnly.value,
        toggle: () => (urgentOnly.value = !urgentOnly.value),
    },
    {
        key: 'late',
        label: `Tertahan > ${LATE_HOURS / 24} hari`,
        value: count((t) => isLate(t, now.value)),
        color: '#d97706',
        active: lateOnly.value,
        toggle: () => (lateOnly.value = !lateOnly.value),
    },
]);

// ---- Board: one column per stage; Gamas and Lainnya only when they hold something.
const CORE_STAGES: TicketStage[] = ['cs', 'noc', 'teknisi', 'pending'];
const columns = computed(() => {
    const stages = filter.value.stage
        ? [filter.value.stage]
        : [...CORE_STAGES, ...(['gamas', 'lain'] as const).filter((s) => shown.value.some((t) => t.stage === s))];
    return stages.map((stage) => ({ stage, items: shown.value.filter((t) => t.stage === stage) }));
});
const STAGE_CHIPS: TicketStage[] = ['cs', 'noc', 'teknisi', 'gamas', 'pending'];

const updatedAt = computed(() =>
    data.value?.fetched_at ? new Date(data.value.fetched_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : null,
);

const mapHref = (number: string) => `${route('map')}?ticket=${encodeURIComponent(number)}`;
const odpHref = (id: number) => `${route('map')}?view=monitoring&select=odp:${id}`;
const people = (t: LiveTicket) => (t.technicians.length ? t.technicians.join(', ') : t.helpdesk);
</script>

<template>
    <Head title="Monitoring" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div ref="root" class="flex min-w-0 flex-1 flex-col gap-3 p-3 sm:gap-4 sm:p-4" :class="isFullscreen && 'overflow-auto bg-background sm:p-6'">
            <!-- Header -->
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Monitoring</h1>
                    <p v-if="section === 'tiket'" class="text-sm text-muted-foreground">
                        <template v-if="updatedAt">Diperbarui {{ updatedAt }} · otomatis tiap menit</template>
                        <template v-else-if="loading">Memuat…</template>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div v-if="section === 'tiket'" class="inline-flex rounded-md border bg-card p-0.5" role="group" aria-label="Tampilan">
                        <button
                            v-for="v in [
                                { key: 'papan', label: 'Papan', icon: Columns3 },
                                { key: 'tabel', label: 'Tabel', icon: Rows3 },
                            ] as const"
                            :key="v.key"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded px-2.5 py-1 text-sm"
                            :class="view === v.key ? 'bg-foreground text-background' : 'hover:bg-muted'"
                            :aria-pressed="view === v.key"
                            @click="setView(v.key)"
                        >
                            <component :is="v.icon" class="size-4" />{{ v.label }}
                        </button>
                    </div>
                    <NativeSelect
                        v-if="section === 'tiket'"
                        :model-value="sort"
                        class="h-9 w-auto"
                        aria-label="Urutkan"
                        @update:model-value="(v) => setSort(v as TicketSort)"
                    >
                        <option value="status">Urut status (alur)</option>
                        <option value="baru">Terbaru dulu</option>
                        <option value="lama">Terlama dulu</option>
                    </NativeSelect>
                    <Button v-if="section === 'tiket'" variant="outline" size="icon" title="Muat ulang" :disabled="loading" @click="load">
                        <LoaderCircle v-if="loading" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" />
                    </Button>
                    <Button
                        v-if="canFullscreen"
                        variant="outline"
                        size="icon"
                        :title="isFullscreen ? 'Keluar layar penuh' : 'Layar penuh (untuk monitor NOC)'"
                        @click="toggleFullscreen"
                    >
                        <Minimize v-if="isFullscreen" class="size-4" /><Maximize v-else class="size-4" />
                    </Button>
                </div>
            </div>

            <!-- Sections: running tickets from Ticketing, ONU status from the NMS -->
            <nav class="flex gap-1 border-b" aria-label="Bagian monitoring">
                <button
                    v-for="sec in [
                        { key: 'tiket', label: 'Tiket', icon: Ticket },
                        { key: 'onu', label: 'ONU', icon: Router },
                    ] as const"
                    :key="sec.key"
                    type="button"
                    class="-mb-px inline-flex items-center gap-1.5 border-b-2 px-3 py-2 text-sm"
                    :class="
                        section === sec.key
                            ? 'border-primary font-medium text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    "
                    :aria-current="section === sec.key ? 'page' : undefined"
                    @click="setSection(sec.key)"
                >
                    <component :is="sec.icon" class="size-4" /> {{ sec.label }}
                </button>
            </nav>

            <OnuMonitor v-if="section === 'onu'" />

            <template v-else>
                <p v-if="data && !data.configured" class="rounded-md bg-muted p-4 text-sm text-muted-foreground">
                    Token API Ticketing belum diatur, jadi tiket belum bisa ditampilkan. Atur di Administrasi → Integrasi Ticketing.
                </p>
                <div v-else-if="!data" class="flex items-center justify-center gap-2 p-10 text-sm text-muted-foreground">
                    <LoaderCircle class="size-4 animate-spin" /> Memuat tiket dari Ticketing…
                </div>

                <template v-else>
                    <p
                        v-if="data.stale"
                        role="alert"
                        class="flex gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
                    >
                        <TriangleAlert class="size-4 shrink-0" />
                        <span>{{ data.error ?? 'Ticketing tidak bisa dihubungi.' }} Data di bawah dari pengambilan terakhir yang berhasil.</span>
                    </p>

                    <!-- Summary: each tile is also a quick filter -->
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-7">
                        <button
                            v-for="tile in tiles"
                            :key="tile.key"
                            type="button"
                            class="min-w-0 rounded-lg border bg-card p-3 text-left transition-colors hover:bg-muted"
                            :class="tile.active && tile.key !== 'all' ? 'ring-2 ring-foreground' : ''"
                            :aria-pressed="tile.key === 'all' ? undefined : tile.active"
                            @click="tile.toggle()"
                        >
                            <span class="flex items-center gap-1.5 truncate text-xs text-muted-foreground">
                                <span v-if="tile.color" class="size-2 shrink-0 rounded-full" :style="{ background: tile.color }" />{{ tile.label }}
                            </span>
                            <span class="mt-1 block text-2xl font-semibold tabular-nums">{{ tile.value }}</span>
                        </button>
                    </div>

                    <!-- Gamas and ODP alerts: the network-wide view -->
                    <div v-if="incidents.length || odpAlerts.length" class="grid gap-3 lg:grid-cols-2">
                        <section v-if="incidents.length" class="rounded-lg border bg-card p-3">
                            <h2 class="mb-2 text-sm font-semibold">Gamas aktif</h2>
                            <ul class="divide-y">
                                <li v-for="g in incidents" :key="g.number" class="flex items-start gap-2 py-2 text-sm">
                                    <span
                                        class="mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded text-white"
                                        :style="{ background: GAMAS_COLOR }"
                                        v-html="stageSvg('gamas', 13)"
                                    />
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium wrap-anywhere">{{ g.title }}</span>
                                        <span class="block text-xs text-muted-foreground">
                                            {{ g.number }} · {{ g.status_label }} · {{ g.ticket_count }} tiket<template v-if="g.area">
                                                · {{ g.area }}</template
                                            ><template v-if="g.technicians.length"> · {{ g.technicians.join(', ') }}</template> ·
                                            {{ ticketAge(g.created_at, now) }}
                                        </span>
                                        <span
                                            v-if="g.on_site"
                                            class="inline-flex items-center gap-1 text-xs font-medium text-green-700 dark:text-green-400"
                                        >
                                            <MapPinCheck class="size-3.5" />{{ onSiteFor(g.on_site_since, now) }}
                                        </span>
                                    </span>
                                    <Link
                                        v-if="g.lat !== null"
                                        :href="mapHref(g.number)"
                                        class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                        title="Lihat di peta"
                                    >
                                        <MapPin class="size-4" />
                                    </Link>
                                </li>
                            </ul>
                        </section>
                        <section v-if="odpAlerts.length" class="rounded-lg border bg-card p-3">
                            <h2 class="text-sm font-semibold">ODP waspada</h2>
                            <p class="mb-2 text-xs text-muted-foreground">
                                Beberapa gangguan terbuka di satu ODP: mungkin masalah di ODP atau jalur sebelumnya.
                            </p>
                            <ul class="flex flex-wrap gap-2">
                                <li v-for="a in odpAlerts" :key="a.odp_id">
                                    <Link
                                        :href="odpHref(a.odp_id)"
                                        class="inline-flex items-center gap-1.5 rounded-full border border-red-300 px-2.5 py-1 text-sm hover:bg-red-50 dark:border-red-900 dark:hover:bg-red-950"
                                    >
                                        <span class="font-medium">{{ a.code }}</span>
                                        <span class="rounded-full bg-red-600 px-1.5 text-xs text-white">{{ a.count }}</span>
                                    </Link>
                                </li>
                            </ul>
                        </section>
                    </div>

                    <!-- Filters -->
                    <div class="flex flex-col gap-2 lg:flex-row lg:items-center">
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="s in STAGE_CHIPS"
                                :key="s"
                                type="button"
                                class="inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs"
                                :class="filter.stage === s ? 'border-foreground bg-foreground text-background' : 'hover:bg-muted'"
                                :aria-pressed="filter.stage === s"
                                @click="set({ stage: filter.stage === s ? null : s })"
                            >
                                <span v-html="stageSvg(s, 13)" />{{ stageLabels[s] }} {{ count((t) => t.stage === s) }}
                            </button>
                        </div>
                        <div class="grid flex-1 grid-cols-2 gap-2 lg:grid-cols-[1fr_1fr_2fr]">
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
                                <option value="GANGGUAN">Gangguan</option>
                                <option value="PSB">PSB</option>
                            </NativeSelect>
                            <Input
                                :model-value="filter.q"
                                type="search"
                                class="col-span-2 h-9 lg:col-span-1"
                                placeholder="Cari nomor, pelanggan, teknisi, ODP…"
                                aria-label="Cari tiket"
                                @update:model-value="(v) => set({ q: String(v) })"
                            />
                        </div>
                    </div>
                    <p v-if="filtered" class="-mt-1 text-xs text-muted-foreground">
                        {{ shown.length }} dari {{ tickets.length }} tiket tampil ·
                        <button type="button" class="font-medium text-foreground underline" @click="clearFilters">Hapus filter</button>
                    </p>

                    <p v-if="!tickets.length" class="rounded-lg border border-dashed bg-card p-10 text-center text-sm text-muted-foreground">
                        Tidak ada tiket yang sedang berjalan.
                    </p>

                    <!-- Board -->
                    <div v-else-if="view === 'papan'" class="grid items-start gap-3 sm:grid-cols-2 xl:grid-cols-4 [&>*]:min-w-0">
                        <section v-for="col in columns" :key="col.stage" class="flex flex-col gap-2 rounded-lg bg-muted/50 p-2">
                            <h2 class="flex items-center gap-1.5 px-1 text-sm font-semibold">
                                <span v-html="stageSvg(col.stage, 15)" />{{ stageLabels[col.stage] }}
                                <span class="ml-auto rounded-full bg-background px-2 text-xs tabular-nums">{{ col.items.length }}</span>
                            </h2>
                            <p v-if="!col.items.length" class="rounded-md border border-dashed bg-card p-3 text-center text-xs text-muted-foreground">
                                Tidak ada.
                            </p>
                            <ul v-else class="flex flex-col gap-2">
                                <li
                                    v-for="t in col.items"
                                    :key="t.number"
                                    class="rounded-md border border-l-4 bg-card p-2.5 text-sm shadow-xs"
                                    :style="{ borderLeftColor: KIND_COLORS[t.kind] }"
                                >
                                    <div class="flex items-start gap-2">
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-baseline gap-x-1.5">
                                                <span class="font-medium wrap-anywhere">{{ t.customer_name ?? 'Tanpa nama' }}</span>
                                                <span
                                                    v-if="t.priority === 'TINGGI'"
                                                    class="rounded bg-red-100 px-1 text-[10px] font-semibold text-red-700 dark:bg-red-950 dark:text-red-300"
                                                    >TINGGI</span
                                                >
                                            </div>
                                            <div class="text-xs" :style="{ color: KIND_COLORS[t.kind] }">
                                                {{ kindLabels[t.kind] }} · {{ t.status_label }}<template v-if="t.queued"> (antrian)</template>
                                            </div>
                                        </div>
                                        <Link
                                            v-if="t.lat !== null"
                                            :href="mapHref(t.number)"
                                            class="-m-1 shrink-0 rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                            title="Lihat di peta"
                                        >
                                            <MapPin class="size-4" />
                                        </Link>
                                    </div>
                                    <p v-if="t.category || t.complaint" class="mt-1 line-clamp-2 text-xs wrap-anywhere">
                                        <span v-if="t.category" class="font-medium">{{ t.category }}</span
                                        ><template v-if="t.category && t.complaint">: </template>{{ t.complaint }}
                                    </p>
                                    <p
                                        v-if="t.on_site"
                                        class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-green-700 dark:text-green-400"
                                    >
                                        <MapPinCheck class="size-3.5" />{{ onSiteFor(t.on_site_since, now) }}
                                    </p>
                                    <p v-if="t.incident" class="mt-1 text-xs font-medium" :style="{ color: GAMAS_COLOR }">
                                        Bagian dari gamas {{ t.incident }}
                                    </p>
                                    <p class="mt-1 text-xs wrap-anywhere text-muted-foreground">
                                        {{ t.number
                                        }}<template v-if="t.odp ?? t.ticketing_odp">
                                            · {{ t.odp ?? t.ticketing_odp }}{{ t.port ? ` port ${t.port}` : '' }}</template
                                        ><template v-if="people(t)"> · {{ people(t) }}</template> ·
                                        <span :class="isLate(t, now) && 'font-medium text-amber-700 dark:text-amber-400'">{{
                                            ticketAge(t.created_at, now)
                                        }}</span>
                                    </p>
                                </li>
                            </ul>
                        </section>
                    </div>

                    <!-- Table -->
                    <div v-else class="overflow-hidden rounded-lg border bg-card">
                        <table class="w-full text-sm">
                            <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th class="p-2 font-medium">Pelanggan</th>
                                    <th class="p-2 font-medium">Status</th>
                                    <th class="hidden p-2 font-medium md:table-cell">Teknisi / Helpdesk</th>
                                    <th class="hidden p-2 font-medium lg:table-cell">ODP</th>
                                    <th class="hidden p-2 font-medium sm:table-cell">Umur</th>
                                    <th class="w-10 p-2"><span class="sr-only">Peta</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="!shown.length">
                                    <td colspan="6" class="p-6 text-center text-muted-foreground">Tidak ada tiket yang cocok dengan filter.</td>
                                </tr>
                                <tr v-for="t in shown" :key="t.number" class="align-top">
                                    <td class="p-2">
                                        <div class="flex items-start gap-2">
                                            <span
                                                class="mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded-full"
                                                :class="t.queued ? 'border-2 border-dashed bg-background' : 'text-white'"
                                                :style="
                                                    t.queued
                                                        ? { borderColor: KIND_COLORS[t.kind], color: KIND_COLORS[t.kind] }
                                                        : { background: KIND_COLORS[t.kind] }
                                                "
                                                :title="stageLabels[t.stage]"
                                                v-html="stageSvg(t.stage, 13)"
                                            />
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-baseline gap-x-1.5">
                                                    <span class="font-medium wrap-anywhere">{{ t.customer_name ?? 'Tanpa nama' }}</span>
                                                    <span
                                                        v-if="t.priority === 'TINGGI'"
                                                        class="rounded bg-red-100 px-1 text-[10px] font-semibold text-red-700 dark:bg-red-950 dark:text-red-300"
                                                        >TINGGI</span
                                                    >
                                                </div>
                                                <div class="text-xs wrap-anywhere text-muted-foreground">
                                                    {{ t.number }}<template v-if="t.category"> · {{ t.category }}</template>
                                                    <span class="sm:hidden"> · {{ ticketAge(t.created_at, now) }}</span>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="p-2">
                                        <div class="text-xs font-medium" :style="{ color: KIND_COLORS[t.kind] }">{{ t.status_label }}</div>
                                        <div
                                            v-if="t.on_site"
                                            class="inline-flex items-center gap-1 text-xs font-medium text-green-700 dark:text-green-400"
                                        >
                                            <MapPinCheck class="size-3.5" />{{ onSiteFor(t.on_site_since, now) }}
                                        </div>
                                        <div v-if="t.incident" class="text-xs" :style="{ color: GAMAS_COLOR }">Gamas {{ t.incident }}</div>
                                    </td>
                                    <td class="hidden p-2 text-xs md:table-cell">{{ people(t) ?? '—' }}</td>
                                    <td class="hidden p-2 text-xs lg:table-cell">
                                        <template v-if="t.odp">{{ t.odp }}{{ t.port ? ` port ${t.port}` : '' }}</template>
                                        <span v-else-if="t.ticketing_odp" class="text-muted-foreground" title="ODP menurut Ticketing">{{
                                            t.ticketing_odp
                                        }}</span>
                                        <template v-else>—</template>
                                    </td>
                                    <td
                                        class="hidden p-2 text-xs whitespace-nowrap sm:table-cell"
                                        :class="isLate(t, now) && 'font-medium text-amber-700 dark:text-amber-400'"
                                    >
                                        {{ ticketAge(t.created_at, now) }}
                                    </td>
                                    <td class="p-2">
                                        <Link
                                            v-if="t.lat !== null"
                                            :href="mapHref(t.number)"
                                            class="inline-flex rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                            title="Lihat di peta"
                                        >
                                            <MapPin class="size-4" />
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </template>
        </div>
    </AppLayout>
</template>
