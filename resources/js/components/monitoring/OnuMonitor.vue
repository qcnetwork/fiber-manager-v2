<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { getJson } from '@/lib/http';
import {
    BAD_RX_COLOR,
    formatDbm,
    isBadRx,
    matchLabels,
    ONU_DOWN,
    ONU_ONLINE,
    onuStatusColor,
    type NmsOltRow,
    type OnuRow,
    type OnuStatus,
} from '@/lib/onus';
import { ticketAge } from '@/lib/tickets';
import { Link, router } from '@inertiajs/vue3';
import { ChevronDown, LoaderCircle, MapPin, RefreshCw, Search, TriangleAlert } from '@lucide/vue';
import { useDocumentVisibility, useIntervalFn, watchDebounced } from '@vueuse/core';
import { computed, onMounted, ref, watch } from 'vue';

/**
 * ONU tab of the Monitoring page: status from the Provolt NMS (copied every two minutes), polled every minute
 * while the browser tab is visible.
 */
const POLL_MS = 60_000;

const data = ref<OnuStatus | null>(null);
const loading = ref(false);
const failed = ref<string | null>(null);
const now = ref(Date.now());
const query = ref('');
const visibility = useDocumentVisibility();

async function load() {
    if (loading.value) return;
    loading.value = true;
    try {
        data.value = await getJson<OnuStatus>(route('monitoring.onus'), { q: query.value.trim().length >= 3 ? query.value.trim() : null });
        failed.value = null;
    } catch (e) {
        failed.value = e instanceof Error ? e.message : 'Gagal memuat status ONU.';
    } finally {
        loading.value = false;
        now.value = Date.now();
    }
}

useIntervalFn(() => {
    now.value = Date.now();
    if (visibility.value === 'visible') load();
}, POLL_MS);
watch(visibility, (v) => v === 'visible' && load());
watchDebounced(query, load, { debounce: 400 });
onMounted(load);

// ---- Summary tiles, each a filter of the problem list
type Filter = 'baru' | 'semua' | 'los' | 'dying' | 'offline' | 'auth' | 'rx';
// New problems first: many ONUs stay down for months (customers who left).
const filter = ref<Filter>('baru');
const recentHours = computed(() => data.value?.thresholds.recent_hours ?? 24);
const isRecent = (o: OnuRow) =>
    ONU_DOWN.includes(o.status_code) &&
    o.status_changed_at !== null &&
    now.value - new Date(o.status_changed_at).getTime() <= recentHours.value * 3_600_000;
const threshold = computed(() => data.value?.thresholds.bad_rx ?? -27);
const FILTER_CODES: Record<Exclude<Filter, 'baru' | 'semua' | 'rx'>, number> = { los: 2, dying: 5, offline: 7, auth: 6 };

const tiles = computed(() => {
    const s = data.value?.summary;
    return [
        { key: 'baru' as const, label: `Baru turun (${recentHours.value} jam)`, value: s?.recent ?? 0, color: '#dc2626' },
        { key: 'semua' as const, label: 'Semua bermasalah', value: s?.problems ?? 0, color: null },
        { key: 'los' as const, label: 'LOS', value: s?.los ?? 0, color: onuStatusColor(2) },
        { key: 'dying' as const, label: 'Dying Gasp (listrik)', value: s?.dying_gasp ?? 0, color: onuStatusColor(5) },
        { key: 'offline' as const, label: 'Offline', value: s?.offline ?? 0, color: onuStatusColor(7) },
        { key: 'auth' as const, label: 'Auth Failed', value: s?.auth_failed ?? 0, color: onuStatusColor(6) },
        { key: 'rx' as const, label: `Redaman < ${threshold.value} dBm`, value: s?.bad_rx ?? 0, color: BAD_RX_COLOR },
    ];
});

const searching = computed(() => query.value.trim().length >= 3);
const shown = computed<OnuRow[]>(() => {
    if (searching.value) return data.value?.results ?? [];
    const rows = data.value?.problems ?? [];
    if (filter.value === 'baru') return rows.filter(isRecent);
    if (filter.value === 'semua') return rows;
    if (filter.value === 'rx') return rows.filter((o) => isBadRx(o, threshold.value));
    return rows.filter((o) => o.status_code === FILTER_CODES[filter.value as keyof typeof FILTER_CODES]);
});

const syncedAt = computed(() =>
    data.value?.synced_at ? new Date(data.value.synced_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : null,
);

// ---- "Cek sekarang": reads one ONU straight from its OLT (at most 10 a minute per user)
const checking = ref<number | null>(null);
function check(onu: OnuRow) {
    router.post(
        route('monitoring.onus.refresh', { onu: onu.id }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (checking.value = onu.id),
            onFinish: () => {
                checking.value = null;
                load();
            },
        },
    );
}

// ---- OLT mapping (administrators)
const mappingOpen = ref(false);
const unmapped = computed(() => data.value?.olts?.nms.filter((o) => o.olt_id === null).length ?? 0);
function mapOlt(olt: NmsOltRow, value: string | number | null | undefined) {
    router.put(
        route('admin.nms-olts.update', { nmsOlt: olt.id }),
        { olt_id: value ? Number(value) : null },
        { preserveScroll: true, preserveState: true, onFinish: load },
    );
}

const place = (o: OnuRow) => `${o.olt ?? 'OLT'} · ${o.pon_port}:${o.onu_number}`;
const customerHref = (id: number) => `${route('map')}?view=monitoring&select=customer:${id}`;
const odpHref = (id: number) => `${route('map')}?view=monitoring&select=odp:${id}`;
const statusText = (o: OnuRow) => (isBadRx(o, threshold.value) ? 'Redaman buruk' : o.status);
const statusColor = (o: OnuRow) => (isBadRx(o, threshold.value) ? BAD_RX_COLOR : onuStatusColor(o.status_code));
</script>

<template>
    <div class="flex flex-col gap-3 sm:gap-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm text-muted-foreground">
                <template v-if="syncedAt">Status dari NMS, disinkron {{ syncedAt }} · otomatis tiap 2 menit</template>
                <template v-else-if="loading">Memuat…</template>
            </p>
            <Button variant="outline" size="icon" title="Muat ulang" :disabled="loading" @click="load">
                <LoaderCircle v-if="loading" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" />
            </Button>
        </div>

        <p v-if="data && !data.configured" class="rounded-xl bg-card p-4 text-sm text-muted-foreground">
            API key NMS Provolt belum diatur, jadi status ONU belum bisa ditampilkan. Isi <code>PROVOLT_API_KEY</code> di <code>.env</code> server
            lalu jalankan <code>php artisan config:clear</code>.
        </p>
        <div v-else-if="!data" class="flex items-center justify-center gap-2 p-10 text-sm text-muted-foreground">
            <template v-if="failed"><TriangleAlert class="size-4" /> {{ failed }}</template>
            <template v-else><LoaderCircle class="size-4 animate-spin" /> Memuat status ONU…</template>
        </div>

        <template v-else>
            <p
                v-if="data.error || data.stale"
                role="alert"
                class="flex gap-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
            >
                <TriangleAlert class="size-4 shrink-0" />
                <span>
                    <template v-if="data.error">Sinkron NMS gagal: {{ data.error }}</template>
                    <template v-else-if="!data.synced_at">Belum pernah sinkron dengan NMS. Tunggu jadwal berikutnya (tiap 2 menit).</template>
                    <template v-else>Sinkron NMS terakhir lebih dari 10 menit lalu.</template>
                    <template v-if="data.synced_at"> Data di bawah dari sinkron terakhir yang berhasil.</template>
                </span>
            </p>

            <!-- Summary: total and the problem kinds, each a filter -->
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-8">
                <div class="rounded-xl bg-card p-3 shadow-[0_0_0_0.5px_rgb(0_0_0/0.06)]">
                    <span class="block truncate text-xs text-muted-foreground">ONU online</span>
                    <span class="mt-1 block text-2xl font-semibold tabular-nums"
                        >{{ data.summary.online }}<span class="text-sm font-normal text-muted-foreground"> / {{ data.summary.total }}</span></span
                    >
                </div>
                <button
                    v-for="tile in tiles"
                    :key="tile.key"
                    type="button"
                    class="min-w-0 rounded-xl bg-card p-3 text-left shadow-[0_0_0_0.5px_rgb(0_0_0/0.06)] transition-colors hover:bg-muted"
                    :class="filter === tile.key && !searching && 'ring-2 ring-primary'"
                    :aria-pressed="filter === tile.key"
                    @click="
                        filter = tile.key;
                        query = '';
                    "
                >
                    <span class="flex items-center gap-1.5 truncate text-xs text-muted-foreground">
                        <span v-if="tile.color" class="size-2 shrink-0 rounded-full" :style="{ background: tile.color }" />{{ tile.label }}
                    </span>
                    <span class="mt-1 block text-2xl font-semibold tabular-nums">{{ tile.value }}</span>
                </button>
            </div>

            <!-- Mass outages: many ONUs down on one PON port or one ODP point at a cable, not at the customers -->
            <div v-if="data.pon_outages.length || data.odp_outages.length" class="grid gap-3 lg:grid-cols-2">
                <section v-if="data.pon_outages.length" class="rounded-xl border border-red-200 bg-card p-3 dark:border-red-900">
                    <h2 class="mb-1 text-sm font-semibold text-red-700 dark:text-red-400">PON terdampak</h2>
                    <p class="mb-2 text-xs text-muted-foreground">
                        {{ data.thresholds.pon_outage }} ONU atau lebih baru LOS ({{ data.thresholds.recent_hours }} jam terakhir) di satu port PON:
                        kemungkinan kabel feeder/distribusi putus.
                    </p>
                    <ul class="max-h-80 divide-y overflow-y-auto">
                        <li v-for="p in data.pon_outages" :key="`${p.nms_olt_id}-${p.pon_port}`" class="flex items-center gap-2 py-2 text-sm">
                            <span class="min-w-0 flex-1">
                                <span class="font-medium">{{ p.olt ?? 'OLT' }} · PON {{ p.pon_port }}</span>
                                <span class="block text-xs text-muted-foreground"
                                    >{{ p.los }} dari {{ p.total }} ONU LOS · sejak {{ ticketAge(p.since, now) || '—' }}</span
                                >
                            </span>
                            <span class="rounded-full bg-red-600 px-2 text-xs leading-5 font-semibold text-white tabular-nums">{{ p.los }}</span>
                        </li>
                    </ul>
                </section>
                <section v-if="data.odp_outages.length" class="rounded-xl border border-red-200 bg-card p-3 dark:border-red-900">
                    <h2 class="mb-1 text-sm font-semibold text-red-700 dark:text-red-400">ODP terdampak</h2>
                    <p class="mb-2 text-xs text-muted-foreground">
                        {{ data.thresholds.odp_outage }} pelanggan atau lebih di satu ODP baru LOS ({{ data.thresholds.recent_hours }} jam terakhir):
                        cek ODP dan kabel ke ODP.
                    </p>
                    <ul class="max-h-80 divide-y overflow-y-auto">
                        <li v-for="o in data.odp_outages" :key="o.odp_id" class="flex items-center gap-2 py-2 text-sm">
                            <span class="min-w-0 flex-1">
                                <Link :href="odpHref(o.odp_id)" class="font-medium text-primary hover:underline">{{ o.code }}</Link>
                                <span class="block text-xs text-muted-foreground"
                                    >{{ o.los }} pelanggan LOS · sejak {{ ticketAge(o.since, now) || '—' }}</span
                                >
                            </span>
                            <span class="rounded-full bg-red-600 px-2 text-xs leading-5 font-semibold text-white tabular-nums">{{ o.los }}</span>
                        </li>
                    </ul>
                </section>
            </div>

            <!-- Problem ONUs, or a search over every ONU -->
            <div class="relative sm:max-w-sm">
                <Search class="absolute top-3 left-3 size-4 text-muted-foreground" />
                <Input v-model="query" type="search" placeholder="Cari SN, nama ONU, pelanggan (semua ONU)…" class="pl-9" aria-label="Cari ONU" />
            </div>

            <div class="overflow-x-auto rounded-xl bg-card shadow-[0_0_0_0.5px_rgb(0_0_0/0.06)]">
                <table v-if="shown.length" class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="p-2 pl-3 font-medium">Pelanggan / ONU</th>
                            <th class="p-2 font-medium">Status</th>
                            <th class="hidden p-2 font-medium sm:table-cell">Redaman</th>
                            <th class="hidden p-2 font-medium md:table-cell">OLT · PON:ONU</th>
                            <th class="hidden p-2 font-medium lg:table-cell">SN</th>
                            <th class="hidden p-2 font-medium sm:table-cell">Sejak</th>
                            <th class="p-2" />
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="o in shown" :key="o.id">
                            <td class="p-2 pl-3 wrap-anywhere">
                                <template v-if="o.customer">
                                    <div class="font-medium">{{ o.customer.name }}</div>
                                    <div class="text-xs text-muted-foreground">
                                        <template v-if="o.odp"
                                            ><Link :href="odpHref(o.odp.id)" class="hover:underline">{{ o.odp.code }}</Link> port {{ o.odp.port }} ·
                                        </template>
                                        <span :title="o.matched_by ? `Dicocokkan lewat ${matchLabels[o.matched_by]}` : undefined">{{
                                            o.customer.code ?? 'tanpa kode'
                                        }}</span>
                                    </div>
                                </template>
                                <template v-else>
                                    <div class="font-medium">{{ o.name ?? o.serial_number ?? 'ONU' }}</div>
                                    <div class="text-xs text-amber-700 dark:text-amber-400">Belum tertaut ke pelanggan FiberMap</div>
                                </template>
                                <div class="text-xs text-muted-foreground md:hidden">{{ place(o) }}</div>
                            </td>
                            <td class="p-2 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5 text-xs font-medium" :style="{ color: statusColor(o) }">
                                    <span class="size-2 rounded-full" :style="{ background: statusColor(o) }" />{{ statusText(o) }}
                                </span>
                                <div class="text-xs text-muted-foreground sm:hidden">{{ formatDbm(o.rx_power) }}</div>
                            </td>
                            <td
                                class="hidden p-2 whitespace-nowrap tabular-nums sm:table-cell"
                                :class="o.rx_power !== null && o.rx_power < threshold && 'font-medium text-orange-600'"
                            >
                                {{ formatDbm(o.rx_power) }}
                            </td>
                            <td class="hidden p-2 text-xs whitespace-nowrap md:table-cell">{{ place(o) }}</td>
                            <td class="hidden p-2 font-mono text-xs lg:table-cell">{{ o.serial_number ?? '—' }}</td>
                            <td class="hidden p-2 text-xs whitespace-nowrap sm:table-cell">
                                {{ o.status_code === ONU_ONLINE && !isBadRx(o, threshold) ? '' : ticketAge(o.status_changed_at, now) || '—' }}
                            </td>
                            <td class="p-2 text-right whitespace-nowrap">
                                <Link
                                    v-if="o.customer"
                                    :href="customerHref(o.customer.id)"
                                    class="inline-flex rounded-full p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"
                                    title="Lihat di peta"
                                >
                                    <MapPin class="size-4" />
                                </Link>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    :disabled="checking !== null"
                                    title="Baca status ONU langsung dari OLT"
                                    @click="check(o)"
                                >
                                    <LoaderCircle v-if="checking === o.id" class="size-3.5 animate-spin" /><RefreshCw v-else class="size-3.5" /> Cek
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="p-6 text-center text-sm text-muted-foreground">
                    {{
                        searching
                            ? 'Tidak ada ONU yang cocok.'
                            : data.summary.total
                              ? filter === 'baru'
                                  ? `Tidak ada ONU yang baru turun dalam ${recentHours} jam terakhir.`
                                  : 'Tidak ada ONU dengan status ini.'
                              : 'Belum ada data ONU dari NMS.'
                    }}
                </p>
            </div>
            <p v-if="!searching" class="text-xs text-muted-foreground">
                {{ data.summary.matched }} dari {{ data.summary.total }} ONU sudah tertaut ke pelanggan FiberMap (lewat SN di FiberMap, SN di
                Ticketing, atau nama "1/1/5:13 Nama").
            </p>

            <!-- Administrators: which FiberMap OLT each NMS OLT is -->
            <section v-if="data.olts" class="rounded-xl bg-card shadow-[0_0_0_0.5px_rgb(0_0_0/0.06)]">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 p-3 text-left text-sm font-semibold"
                    :aria-expanded="mappingOpen"
                    @click="mappingOpen = !mappingOpen"
                >
                    <span class="flex-1"
                        >Pemetaan OLT NMS ke FiberMap<span v-if="unmapped" class="ml-2 rounded-full bg-amber-500 px-2 text-xs font-medium text-white"
                            >{{ unmapped }} belum</span
                        ></span
                    >
                    <ChevronDown class="size-4 transition-transform" :class="mappingOpen && 'rotate-180'" />
                </button>
                <div v-if="mappingOpen" class="border-t border-foreground/10 p-3">
                    <p class="mb-2 text-xs text-muted-foreground">
                        Dipakai untuk menentukan area ONU yang belum tertaut ke pelanggan, dan mencocokkan pelanggan bernama "1/1/5:13 Nama".
                    </p>
                    <ul class="divide-y">
                        <li v-for="olt in data.olts.nms" :key="olt.id" class="flex flex-wrap items-center gap-2 py-2 text-sm">
                            <span class="min-w-0 flex-1">
                                <span class="font-medium">{{ olt.name }}</span>
                                <span class="block text-xs text-muted-foreground">{{
                                    [olt.model, `${olt.onu_count} ONU`, olt.watcher === 'active' ? null : `watcher ${olt.watcher ?? '?'}`]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}</span>
                            </span>
                            <NativeSelect
                                :model-value="olt.olt_id"
                                class="h-9 w-auto min-w-44"
                                :aria-label="`OLT FiberMap untuk ${olt.name}`"
                                @update:model-value="(v) => mapOlt(olt, v)"
                            >
                                <option :value="null">— Belum dipetakan —</option>
                                <option v-for="f in data.olts.fibermap" :key="f.id" :value="f.id">
                                    {{ f.code }}{{ f.area ? ` (${f.area})` : '' }}
                                </option>
                            </NativeSelect>
                        </li>
                    </ul>
                    <p v-if="!data.olts.nms.length" class="text-sm text-muted-foreground">Belum ada OLT dari NMS. Tunggu sinkron pertama.</p>
                </div>
            </section>
        </template>
    </div>
</template>
