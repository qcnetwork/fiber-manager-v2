<script setup lang="ts">
import TicketingCustomerPicker from '@/components/TicketingCustomerPicker.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import type { BreadcrumbItem, TicketingCustomer } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { ChevronLeft, ChevronRight, ExternalLink, Link2, LoaderCircle, RefreshCw, TriangleAlert, X } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';

type Tab = 'belum-tertaut' | 'beda-lokasi' | 'beda-odp' | 'beda-sn' | 'belum-dipasang';

interface Run {
    mode: 'penuh' | 'berubah';
    fetched: number;
    created: number;
    changed: number;
    customers_updated: number;
    devices_fetched: number;
    serials_filled: number;
    customers_added: number;
    error: string | null;
    started_at: string;
    finished_at: string | null;
    by: string | null;
}

interface Page<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
}

interface UnlinkedRow {
    id: number;
    name: string;
    customer_code: string | null;
    phone: string | null;
    address: string | null;
    area: string | null;
    odp: string | null;
    port: number | null;
}
interface LocationRow {
    id: number;
    name: string;
    customer_code: string;
    lat: number;
    lng: number;
    odp: string | null;
    ticketing_lat: number;
    ticketing_lng: number;
    distance_m: number;
}
interface SerialRow {
    id: number;
    name: string;
    customer_code: string;
    ont_sn: string | null;
    odp: string | null;
    port: number | null;
    reason: 'beda' | 'banyak';
    devices: { serial_number: string; item_name: string | null; installed_at: string | null }[];
}
interface NetworkRow {
    id: number;
    name: string;
    customer_code: string;
    odp: string | null;
    port: number | null;
    ticketing_odp: string | null;
    ticketing_port: number | null;
}

const props = defineProps<{
    configured: boolean;
    lastRun: Run | null;
    lastSuccess: Run | null;
    summary: { ticketing: number; customers: number; linked: number; unlinked: number; not_installed: number; devices: number };
    tab: Tab;
    filters: { q: string | null };
    tolerance: number;
    rows: Page<UnlinkedRow | LocationRow | NetworkRow | SerialRow | TicketingCustomer>;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Integrasi Ticketing', href: '/admin/ticketing' }];
const page = usePage();
const pageErrors = computed(() => page.props.errors as Record<string, string>);

const tabs = computed<{ key: Tab; label: string; count?: number }[]>(() => [
    { key: 'belum-tertaut', label: 'Belum tertaut', count: props.summary.unlinked },
    { key: 'beda-lokasi', label: 'Beda lokasi' },
    { key: 'beda-odp', label: 'Beda ODP/port' },
    { key: 'beda-sn', label: 'Beda SN ONT' },
    { key: 'belum-dipasang', label: 'Belum dipasang di FiberMap', count: props.summary.not_installed },
]);

// ---- Search, per tab, as a query parameter
const q = ref(props.filters.q ?? '');
function go(tab: Tab, query = q.value) {
    router.get(
        route('admin.ticketing.index'),
        { tab, ...(query.trim() ? { q: query.trim() } : {}) },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
watchDebounced(q, () => go(props.tab), { debounce: 400 });
function switchTab(tab: Tab) {
    q.value = '';
    linking.value = null;
    go(tab, '');
}

// ---- Sync now
const syncing = ref(false);
function syncNow(full = false) {
    if (full && !confirm('Ambil ulang SEMUA pelanggan dari Ticketing? Biasanya cukup "Sinkron sekarang".')) return;
    router.post(
        route('admin.ticketing.sync'),
        { full },
        { preserveScroll: true, onStart: () => (syncing.value = true), onFinish: () => (syncing.value = false) },
    );
}

// ---- Linking a FiberMap customer to a Ticketing customer
const linking = ref<UnlinkedRow | null>(null);
const chosen = ref<TicketingCustomer | null>(null);
const linkPanel = ref<InstanceType<typeof Card> | null>(null);
function startLink(row: UnlinkedRow) {
    linking.value = row;
    chosen.value = null;
    // On a phone the panel sits far above the row that was tapped.
    nextTick(() => (linkPanel.value?.$el as HTMLElement | undefined)?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}
function confirmLink() {
    if (!linking.value || !chosen.value) return;
    router.post(
        route('admin.ticketing.link'),
        { customer_id: linking.value.id, ticketing_id: chosen.value.ticketing_id },
        { preserveScroll: true, onSuccess: () => (linking.value = null) },
    );
}

// ---- Display
const formatTime = (iso: string) =>
    new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const formatDate = (date: string) => new Date(date).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const mapsUrl = (lat: number, lng: number) => `https://www.google.com/maps?q=${lat},${lng}`;
const formatDistance = (m: number) => (m >= 1000 ? `${(m / 1000).toFixed(1).replace('.', ',')} km` : `${m} m`);
const differs = (a: string | null | undefined, b: string | null | undefined) => (a ?? '').trim().toLowerCase() !== (b ?? '').trim().toLowerCase();
</script>

<template>
    <Head title="Integrasi Ticketing" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-1 flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-lg font-semibold">Integrasi Ticketing</h1>
                    <p class="text-sm text-muted-foreground">
                        Nama, WA, alamat dan SN ONT pelanggan diambil dari Ticketing tiap 10 menit. ODP, port dan lokasi tetap mengikuti FiberMap.
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button :disabled="!configured || syncing" @click="syncNow(false)">
                        <LoaderCircle v-if="syncing" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" /> Sinkron sekarang
                    </Button>
                    <Button variant="outline" :disabled="!configured || syncing" @click="syncNow(true)">Sinkron penuh</Button>
                </div>
            </div>

            <p
                v-if="!configured"
                role="alert"
                class="flex gap-2 rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100"
            >
                <TriangleAlert class="size-4 shrink-0" />
                <span
                    >Token API Ticketing belum diatur. Isi <code>TICKETING_API_TOKEN</code> di <code>.env</code> server lalu jalankan
                    <code>php artisan config:clear</code>.</span
                >
            </p>
            <p
                v-else-if="lastRun?.error"
                role="alert"
                class="flex gap-2 rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200"
            >
                <TriangleAlert class="size-4 shrink-0" />
                <span>Sinkron terakhir ({{ formatTime(lastRun.started_at) }}) gagal: {{ lastRun.error }}</span>
            </p>

            <!-- Status and totals -->
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card class="py-0"
                    ><CardContent class="p-4">
                        <div class="text-xs text-muted-foreground">Sinkron berhasil terakhir</div>
                        <div class="text-base font-semibold">{{ lastSuccess ? formatTime(lastSuccess.started_at) : 'Belum pernah' }}</div>
                        <div v-if="lastSuccess" class="text-xs text-muted-foreground">
                            {{ lastSuccess.mode }} · {{ lastSuccess.fetched }} diambil · {{ lastSuccess.customers_updated }} diperbarui ·
                            {{ lastSuccess.customers_added }} ditambahkan · {{ lastSuccess.serials_filled }} SN diisi<template v-if="lastSuccess.by">
                                · oleh {{ lastSuccess.by }}</template
                            >
                        </div>
                    </CardContent></Card
                >
                <Card class="py-0"
                    ><CardContent class="p-4">
                        <div class="text-xs text-muted-foreground">Pelanggan di Ticketing</div>
                        <div class="text-2xl font-semibold tabular-nums">{{ summary.ticketing }}</div>
                    </CardContent></Card
                >
                <Card class="py-0"
                    ><CardContent class="p-4">
                        <div class="text-xs text-muted-foreground">Pelanggan FiberMap tertaut</div>
                        <div class="text-2xl font-semibold tabular-nums">
                            {{ summary.linked }} <span class="text-sm font-normal text-muted-foreground">/ {{ summary.customers }}</span>
                        </div>
                        <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-muted">
                            <div
                                class="h-full bg-green-600"
                                :style="{ width: `${summary.customers ? (summary.linked / summary.customers) * 100 : 0}%` }"
                            />
                        </div> </CardContent
                ></Card>
                <Card class="py-0"
                    ><CardContent class="p-4">
                        <div class="text-xs text-muted-foreground">Belum tertaut</div>
                        <div class="text-2xl font-semibold tabular-nums" :class="summary.unlinked > 0 && 'text-amber-600'">
                            {{ summary.unlinked }}
                        </div>
                    </CardContent></Card
                >
            </div>

            <!-- Tabs -->
            <div class="flex gap-1 overflow-x-auto border-b">
                <button
                    v-for="t in tabs"
                    :key="t.key"
                    type="button"
                    class="-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap"
                    :class="tab === t.key ? 'border-foreground font-medium' : 'border-transparent text-muted-foreground hover:text-foreground'"
                    @click="switchTab(t.key)"
                >
                    {{ t.label
                    }}<span v-if="t.count !== undefined" class="ml-1.5 rounded-full bg-muted px-1.5 text-xs tabular-nums">{{ t.count }}</span>
                </button>
            </div>

            <p class="text-sm text-muted-foreground">
                <template v-if="tab === 'belum-tertaut'"
                    >Pelanggan FiberMap yang kodenya kosong atau tidak ada di Ticketing. Tautkan ke pelanggan Ticketing supaya nama, WA dan alamatnya
                    ikut Ticketing.</template
                >
                <template v-else-if="tab === 'beda-lokasi'"
                    >Titik di FiberMap dan Ticketing berjarak lebih dari {{ tolerance }} m. Lokasi FiberMap tetap dipakai; betulkan di aplikasi yang
                    salah.</template
                >
                <template v-else-if="tab === 'beda-odp'"
                    >ODP/port di Ticketing tidak sama dengan FiberMap. FiberMap acuannya; betulkan data di Ticketing.</template
                >
                <template v-else-if="tab === 'beda-sn'"
                    >SN ONT diambil dari perangkat yang tercatat terpasang di Ticketing ({{ summary.devices }} perangkat), hanya untuk SN yang kosong
                    atau modem yang sudah diganti. Di sini SN di FiberMap tidak dikenal Ticketing, atau Ticketing mencatat lebih dari satu perangkat;
                    SN FiberMap tidak diubah, betulkan di aplikasi yang salah.</template
                >
                <template v-else>Pelanggan Ticketing yang belum ada di FiberMap. Mereka bisa dipilih saat mengisi port ODP di peta.</template>
            </p>

            <Input v-model="q" type="search" placeholder="Cari nama, kode, WA atau alamat…" aria-label="Cari" class="h-10 sm:max-w-sm" />

            <!-- Link panel -->
            <Card v-if="linking" ref="linkPanel" class="scroll-mt-4 border-blue-300 py-0">
                <CardContent class="flex flex-col gap-3 p-4">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="text-sm font-semibold">Tautkan {{ linking.name }}</div>
                            <div class="text-xs text-muted-foreground">
                                Kode FiberMap sekarang: {{ linking.customer_code ?? 'kosong'
                                }}<template v-if="linking.odp"> · {{ linking.odp }} port {{ linking.port }}</template>
                            </div>
                        </div>
                        <Button variant="ghost" size="icon" title="Batal" @click="linking = null"><X class="size-4" /></Button>
                    </div>

                    <TicketingCustomerPicker v-if="!chosen" :key="linking.id" :initial-query="linking.name" @pick="chosen = $event" />

                    <template v-else>
                        <table class="w-full text-sm">
                            <thead class="text-left text-xs text-muted-foreground">
                                <tr>
                                    <th class="py-1 font-medium"></th>
                                    <th class="py-1 font-medium">FiberMap sekarang</th>
                                    <th class="py-1 font-medium">Menjadi (dari Ticketing)</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y align-top">
                                <tr>
                                    <td class="py-1 pr-2 text-muted-foreground">Kode</td>
                                    <td class="py-1 pr-2">{{ linking.customer_code ?? '—' }}</td>
                                    <td
                                        class="py-1 font-mono"
                                        :class="
                                            differs(linking.customer_code, chosen.ticketing_id) && 'font-semibold text-blue-700 dark:text-blue-300'
                                        "
                                    >
                                        {{ chosen.ticketing_id }}
                                    </td>
                                </tr>
                                <tr>
                                    <td class="py-1 pr-2 text-muted-foreground">Nama</td>
                                    <td class="py-1 pr-2">{{ linking.name }}</td>
                                    <td class="py-1" :class="differs(linking.name, chosen.name) && 'font-semibold text-blue-700 dark:text-blue-300'">
                                        {{ chosen.name }}
                                    </td>
                                </tr>
                                <tr>
                                    <td class="py-1 pr-2 text-muted-foreground">WA</td>
                                    <td class="py-1 pr-2">{{ linking.phone ?? '—' }}</td>
                                    <td
                                        class="py-1"
                                        :class="differs(linking.phone, chosen.phone) && 'font-semibold text-blue-700 dark:text-blue-300'"
                                    >
                                        {{ chosen.phone ?? '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td class="py-1 pr-2 text-muted-foreground">Alamat</td>
                                    <td class="py-1 pr-2 wrap-anywhere">{{ linking.address ?? '—' }}</td>
                                    <td
                                        class="py-1 wrap-anywhere"
                                        :class="differs(linking.address, chosen.address) && 'font-semibold text-blue-700 dark:text-blue-300'"
                                    >
                                        {{ chosen.address ?? '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="text-xs text-muted-foreground">
                            Port, ODP, lokasi dan paket di FiberMap tidak berubah. SN ONT diisi dari Ticketing hanya kalau masih kosong.
                        </p>
                        <p v-if="pageErrors.ticketing_id" class="text-sm text-red-600">{{ pageErrors.ticketing_id }}</p>
                        <div class="flex gap-2">
                            <Button @click="confirmLink"><Link2 class="size-4" /> Tautkan</Button>
                            <Button variant="outline" @click="chosen = null">Pilih yang lain</Button>
                        </div>
                    </template>
                </CardContent>
            </Card>

            <!-- Rows -->
            <Card class="py-0">
                <CardContent class="overflow-x-auto p-0">
                    <table v-if="rows.data.length" class="w-full text-sm">
                        <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr v-if="tab === 'belum-tertaut'">
                                <th class="px-4 py-2 font-medium">Pelanggan FiberMap</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">Kode</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">ODP · port</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">Area</th>
                                <th />
                            </tr>
                            <tr v-else-if="tab === 'beda-lokasi'">
                                <th class="px-4 py-2 font-medium">Pelanggan</th>
                                <th class="px-4 py-2 text-right font-medium">Selisih</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">Titik FiberMap (acuan)</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">Titik Ticketing</th>
                            </tr>
                            <tr v-else-if="tab === 'beda-odp'">
                                <th class="px-4 py-2 font-medium">Pelanggan</th>
                                <th class="px-4 py-2 font-medium">FiberMap (acuan)</th>
                                <th class="px-4 py-2 font-medium">Ticketing</th>
                            </tr>
                            <tr v-else-if="tab === 'beda-sn'">
                                <th class="px-4 py-2 font-medium">Pelanggan</th>
                                <th class="px-4 py-2 font-medium">SN di FiberMap</th>
                                <th class="px-4 py-2 font-medium">Terpasang menurut Ticketing</th>
                            </tr>
                            <tr v-else>
                                <th class="px-4 py-2 font-medium">Pelanggan Ticketing</th>
                                <th class="px-4 py-2 font-medium">ID</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">WA</th>
                                <th class="hidden px-4 py-2 font-medium sm:table-cell">Alamat</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <template v-if="tab === 'belum-tertaut'">
                                <tr
                                    v-for="r in rows.data as UnlinkedRow[]"
                                    :key="r.id"
                                    :class="linking?.id === r.id && 'bg-blue-50 dark:bg-blue-950'"
                                >
                                    <td class="px-4 py-2 wrap-anywhere">
                                        <div class="font-medium">{{ r.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ [r.phone, r.address].filter(Boolean).join(' · ') }}</div>
                                        <!-- On a phone the code, port and area columns are hidden; shown here instead. -->
                                        <div class="mt-0.5 text-xs text-muted-foreground sm:hidden">
                                            <span class="font-mono">{{ r.customer_code ?? 'tanpa kode' }}</span
                                            ><template v-if="r.odp"> · {{ r.odp }} port {{ r.port }}</template
                                            ><template v-if="r.area"> · {{ r.area }}</template>
                                        </div>
                                    </td>
                                    <td class="hidden px-4 py-2 font-mono text-xs sm:table-cell">{{ r.customer_code ?? '—' }}</td>
                                    <td class="hidden px-4 py-2 whitespace-nowrap sm:table-cell">{{ r.odp ? `${r.odp} · ${r.port}` : '—' }}</td>
                                    <td class="hidden px-4 py-2 sm:table-cell">{{ r.area ?? '—' }}</td>
                                    <td class="px-4 py-2 text-right align-top sm:align-middle">
                                        <Button size="sm" variant="outline" :disabled="!summary.ticketing" @click="startLink(r)"
                                            ><Link2 class="size-4" /> Tautkan</Button
                                        >
                                    </td>
                                </tr>
                            </template>
                            <template v-else-if="tab === 'beda-lokasi'">
                                <tr v-for="r in rows.data as LocationRow[]" :key="r.id">
                                    <td class="px-4 py-2 wrap-anywhere">
                                        <div class="font-medium">{{ r.name }}</div>
                                        <div class="text-xs text-muted-foreground">
                                            {{ r.customer_code }}<template v-if="r.odp"> · {{ r.odp }}</template>
                                        </div>
                                        <div class="mt-1 flex flex-wrap gap-x-3 text-xs sm:hidden">
                                            <a
                                                :href="mapsUrl(r.lat, r.lng)"
                                                target="_blank"
                                                rel="noopener"
                                                class="inline-flex items-center gap-1 py-1 text-blue-600 dark:text-blue-400"
                                                >Titik FiberMap <ExternalLink class="size-3"
                                            /></a>
                                            <a
                                                :href="mapsUrl(r.ticketing_lat, r.ticketing_lng)"
                                                target="_blank"
                                                rel="noopener"
                                                class="inline-flex items-center gap-1 py-1 text-blue-600 dark:text-blue-400"
                                                >Titik Ticketing <ExternalLink class="size-3"
                                            /></a>
                                        </div>
                                    </td>
                                    <td class="px-4 py-2 text-right align-top font-semibold whitespace-nowrap tabular-nums sm:align-middle">
                                        {{ formatDistance(r.distance_m) }}
                                    </td>
                                    <td class="hidden px-4 py-2 sm:table-cell">
                                        <a
                                            :href="mapsUrl(r.lat, r.lng)"
                                            target="_blank"
                                            rel="noopener"
                                            class="inline-flex items-center gap-1 text-blue-600 hover:underline dark:text-blue-400"
                                            >{{ r.lat.toFixed(6) }}, {{ r.lng.toFixed(6) }} <ExternalLink class="size-3"
                                        /></a>
                                    </td>
                                    <td class="hidden px-4 py-2 sm:table-cell">
                                        <a
                                            :href="mapsUrl(r.ticketing_lat, r.ticketing_lng)"
                                            target="_blank"
                                            rel="noopener"
                                            class="inline-flex items-center gap-1 text-blue-600 hover:underline dark:text-blue-400"
                                            >{{ r.ticketing_lat.toFixed(6) }}, {{ r.ticketing_lng.toFixed(6) }} <ExternalLink class="size-3"
                                        /></a>
                                    </td>
                                </tr>
                            </template>
                            <template v-else-if="tab === 'beda-odp'">
                                <tr v-for="r in rows.data as NetworkRow[]" :key="r.id">
                                    <td class="px-4 py-2 wrap-anywhere">
                                        <div class="font-medium">{{ r.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ r.customer_code }}</div>
                                    </td>
                                    <td class="px-4 py-2 font-medium sm:whitespace-nowrap">
                                        {{ r.odp ? `${r.odp} · port ${r.port}` : 'Belum di port ODP' }}
                                    </td>
                                    <td class="px-4 py-2 text-amber-700 sm:whitespace-nowrap dark:text-amber-300">
                                        {{ r.ticketing_odp ? `${r.ticketing_odp} · port ${r.ticketing_port ?? '?'}` : 'Kosong' }}
                                    </td>
                                </tr>
                            </template>
                            <template v-else-if="tab === 'beda-sn'">
                                <tr v-for="r in rows.data as SerialRow[]" :key="r.id">
                                    <td class="px-4 py-2 wrap-anywhere">
                                        <div class="font-medium">{{ r.name }}</div>
                                        <div class="text-xs text-muted-foreground">
                                            {{ r.customer_code }}<template v-if="r.odp"> · {{ r.odp }} port {{ r.port }}</template>
                                        </div>
                                    </td>
                                    <td class="px-4 py-2 font-mono text-xs wrap-anywhere">{{ r.ont_sn ?? 'Kosong' }}</td>
                                    <td class="px-4 py-2 text-amber-700 dark:text-amber-300">
                                        <div v-for="d in r.devices" :key="d.serial_number" class="wrap-anywhere">
                                            <span class="font-mono text-xs">{{ d.serial_number }}</span>
                                            <span class="text-xs text-muted-foreground"
                                                >{{ d.item_name ? ` · ${d.item_name}` : ''
                                                }}{{ d.installed_at ? ` · dipasang ${formatDate(d.installed_at)}` : '' }}</span
                                            >
                                        </div>
                                        <div v-if="r.reason === 'banyak'" class="text-xs">Lebih dari satu perangkat terpasang</div>
                                    </td>
                                </tr>
                            </template>
                            <template v-else>
                                <tr v-for="r in rows.data as TicketingCustomer[]" :key="r.ticketing_id">
                                    <td class="px-4 py-2 wrap-anywhere">
                                        <div class="font-medium">{{ r.name }}</div>
                                        <div class="text-xs text-muted-foreground sm:hidden">
                                            {{ [r.phone, r.address].filter(Boolean).join(' · ') || '—' }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-2 align-top font-mono text-xs sm:align-middle">{{ r.ticketing_id }}</td>
                                    <td class="hidden px-4 py-2 whitespace-nowrap sm:table-cell">{{ r.phone ?? '—' }}</td>
                                    <td class="hidden px-4 py-2 wrap-anywhere sm:table-cell">{{ r.address ?? '—' }}</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p v-else class="p-6 text-center text-sm text-muted-foreground">
                        {{
                            q
                                ? 'Tidak ada yang cocok dengan pencarian.'
                                : summary.ticketing
                                  ? 'Tidak ada data di sini.'
                                  : 'Belum ada data dari Ticketing. Jalankan sinkron dulu.'
                        }}
                    </p>
                </CardContent>
            </Card>

            <div v-if="rows.last_page > 1" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="text-muted-foreground">Halaman {{ rows.current_page }} dari {{ rows.last_page }} · {{ rows.total }} baris</span>
                <div class="flex gap-2">
                    <Button as-child variant="outline" size="sm" :disabled="!rows.prev_page_url">
                        <component :is="rows.prev_page_url ? Link : 'span'" :href="rows.prev_page_url ?? undefined" preserve-scroll preserve-state>
                            <ChevronLeft class="size-4" /> Sebelumnya
                        </component>
                    </Button>
                    <Button as-child variant="outline" size="sm" :disabled="!rows.next_page_url">
                        <component :is="rows.next_page_url ? Link : 'span'" :href="rows.next_page_url ?? undefined" preserve-scroll preserve-state>
                            Berikutnya <ChevronRight class="size-4" />
                        </component>
                    </Button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
