<script setup lang="ts">
import PhotoGallery from '@/components/map/PhotoGallery.vue';
import { Button } from '@/components/ui/button';
import { cableTypes, formatLength } from '@/lib/cables';
import type { Customer } from '@/types';
import { BAD_RX_COLOR, formatDbm, ONU_ONLINE, onuStatusColor } from '@/lib/onus';
import { ticketAge } from '@/lib/tickets';
import { router } from '@inertiajs/vue3';
import { ArrowRightLeft, Link2, LoaderCircle, MapPinOff, Navigation, Pencil, RefreshCw, X } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    customer: Customer;
    canEdit: boolean;
    canDelete: boolean;
}>();

const emit = defineEmits<{
    edit: [];
    move: [];
    close: [];
    refresh: [];
    selectOdp: [id: number];
    selectCable: [id: number];
}>();

const odp = computed(() => props.customer.port?.odp ?? null);
// Ticketing keeps its own copy of the ODP/port; FiberMap is the reference, so a difference is only pointed out.
const ticketingOdpDiffers = computed(() => {
    const network = props.customer.ticketing?.network;
    if (!props.customer.ticketing) return false;
    const tOdp = (network?.odp ?? '').trim().toLowerCase();
    const fOdp = (odp.value?.code ?? '').toLowerCase();
    if (!tOdp && !fOdp) return false;
    return tOdp !== fOdp || Number(network?.odp_port ?? 0) !== (props.customer.port?.number ?? 0);
});
const hasLocation = computed(() => props.customer.lat !== null && props.customer.lng !== null);
const navUrl = computed(() => `https://www.google.com/maps/dir/?api=1&destination=${props.customer.lat},${props.customer.lng}`);

// Straight-line distance from the ODP, a quick check that the location and the port fit together.
const odpDistance = computed(() => {
    const o = odp.value;
    const c = props.customer;
    if (!o || c.lat === null || c.lng === null) return null;
    const rad = Math.PI / 180;
    const dLat = (c.lat - o.lat) * rad;
    const dLng = (c.lng - o.lng) * rad;
    const a = Math.sin(dLat / 2) ** 2 + Math.cos(o.lat * rad) * Math.cos(c.lat * rad) * Math.sin(dLng / 2) ** 2;
    return 2 * 6371000 * Math.asin(Math.sqrt(a));
});
// ---- ONU from the NMS: status, signal, last changes, and a read straight from the OLT ("Cek").
const onu = computed(() => props.customer.onu ?? null);
const badRx = computed(() => props.customer.bad_rx ?? -27);
const weak = computed(() => !!onu.value && onu.value.status_code === ONU_ONLINE && onu.value.rx_power !== null && onu.value.rx_power < badRx.value);
const onuColor = computed(() => (weak.value ? BAD_RX_COLOR : onuStatusColor(onu.value?.status_code ?? 0)));
const checking = ref(false);
function checkOnu() {
    if (!onu.value) return;
    router.post(
        route('monitoring.onus.refresh', { onu: onu.value.id }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (checking.value = true),
            onFinish: () => {
                checking.value = false;
                emit('refresh');
            },
        },
    );
}
const formatTime = (iso: string) => new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <div class="text-xs font-medium text-muted-foreground">Pelanggan · {{ customer.area?.name }}</div>
                <h2 class="text-lg leading-tight font-semibold">{{ customer.name }}</h2>
                <div v-if="customer.customer_code" class="truncate text-sm text-muted-foreground">{{ customer.customer_code }}</div>
                <span
                    v-if="customer.ticketing"
                    class="mt-1 inline-flex items-center gap-1 rounded bg-green-100 px-1.5 py-0.5 text-[11px] font-medium text-green-800 dark:bg-green-950 dark:text-green-200"
                    title="Nama, HP dan alamat diambil dari aplikasi Ticketing"
                >
                    <Link2 class="size-3" /> Tertaut ke Ticketing
                </span>
            </div>
            <Button variant="ghost" size="icon" @click="emit('close')"><X class="size-4" /></Button>
        </div>

        <!-- ONU status from the NMS -->
        <section v-if="onu" class="rounded-xl bg-muted/60 p-3 text-sm">
            <div class="flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <div class="text-xs font-medium text-muted-foreground">
                        ONU · {{ onu.olt ?? 'OLT' }} · {{ onu.pon_port }}:{{ onu.onu_number }}
                    </div>
                    <div class="flex items-center gap-1.5 font-semibold" :style="{ color: onuColor }">
                        <span class="size-2.5 rounded-full" :style="{ background: onuColor }" />{{ weak ? 'Redaman buruk' : onu.status }}
                        <span v-if="onu.status_changed_at && onu.status_code !== ONU_ONLINE" class="text-xs font-normal text-muted-foreground"
                            >sejak {{ ticketAge(onu.status_changed_at) }}</span
                        >
                    </div>
                </div>
                <Button size="sm" variant="outline" :disabled="checking" title="Baca status ONU langsung dari OLT" @click="checkOnu">
                    <LoaderCircle v-if="checking" class="size-3.5 animate-spin" /><RefreshCw v-else class="size-3.5" /> Cek
                </Button>
            </div>
            <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
                <dt class="text-muted-foreground">Rx ONU</dt>
                <dd class="tabular-nums" :class="weak && 'font-semibold text-orange-600'">{{ formatDbm(onu.rx_power) }}</dd>
                <dt class="text-muted-foreground">Tx ONU</dt>
                <dd class="tabular-nums">{{ formatDbm(onu.tx_power) }}</dd>
                <dt class="text-muted-foreground">SN di NMS</dt>
                <dd class="font-mono">{{ onu.serial_number ?? '—' }}</dd>
                <dt v-if="onu.name" class="text-muted-foreground">Nama di OLT</dt>
                <dd v-if="onu.name" class="wrap-anywhere">{{ onu.name }}</dd>
            </dl>
            <div v-if="onu.events.length" class="mt-2 border-t border-foreground/10 pt-2">
                <div class="mb-1 text-xs font-medium text-muted-foreground">Perubahan status</div>
                <ul class="space-y-0.5 text-xs">
                    <li v-for="(e, i) in onu.events" :key="i" class="flex gap-2">
                        <span class="w-24 shrink-0 text-muted-foreground tabular-nums">{{ formatTime(e.at) }}</span>
                        <span
                            >{{ e.from ?? '?' }} → <span class="font-medium" :style="{ color: onuStatusColor(e.to_code) }">{{ e.to }}</span></span
                        >
                    </li>
                </ul>
            </div>
        </section>

        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
            <dt class="text-muted-foreground">ODP</dt>
            <dd>
                <template v-if="odp">
                    <button class="font-medium text-blue-600 hover:underline dark:text-blue-400" @click="emit('selectOdp', odp.id)">
                        {{ odp.code }}
                    </button>
                    · port {{ customer.port!.number }}
                </template>
                <span v-else class="text-amber-700 dark:text-amber-300">Belum terhubung ke port</span>
                <div v-if="ticketingOdpDiffers" class="text-xs text-amber-700 dark:text-amber-300">
                    Di Ticketing: {{ customer.ticketing!.network?.odp ?? 'kosong'
                    }}<template v-if="customer.ticketing!.network?.odp_port"> · port {{ customer.ticketing!.network.odp_port }}</template>
                    (FiberMap yang dipakai)
                </div>
            </dd>
            <dt class="text-muted-foreground">No. HP</dt>
            <dd>
                <a v-if="customer.phone" :href="`tel:${customer.phone}`" class="text-blue-600 hover:underline dark:text-blue-400">{{
                    customer.phone
                }}</a>
                <span v-else>—</span>
            </dd>
            <dt class="text-muted-foreground">Alamat</dt>
            <dd>{{ customer.address ?? '—' }}</dd>
            <dt class="text-muted-foreground">Paket</dt>
            <dd>{{ customer.package ?? '—' }}</dd>
            <dt class="text-muted-foreground">SN ONT</dt>
            <dd class="font-mono text-xs">{{ customer.ont_sn ?? '—' }}</dd>
            <dt class="text-muted-foreground">Koordinat</dt>
            <dd v-if="hasLocation" class="font-mono text-xs">
                {{ customer.lat!.toFixed(6) }}, {{ customer.lng!.toFixed(6) }}
                <div v-if="odpDistance !== null" class="font-sans text-muted-foreground">{{ formatLength(odpDistance) }} dari ODP (garis lurus)</div>
            </dd>
            <dd v-else class="flex items-center gap-1 text-muted-foreground"><MapPinOff class="size-3.5" /> Belum ada</dd>
            <dt class="text-muted-foreground">Kabel drop</dt>
            <dd>
                <template v-if="customer.cables?.length">
                    <div v-for="c in customer.cables" :key="c.id">
                        <button class="font-medium text-blue-600 hover:underline dark:text-blue-400" @click="emit('selectCable', c.id)">
                            {{ c.code ?? `Kabel ${cableTypes[c.type]?.label ?? c.type}` }}
                        </button>
                        <span class="text-muted-foreground"> · {{ formatLength(c.length_m) }}</span>
                    </div>
                </template>
                <span v-else class="text-muted-foreground">Belum digambar</span>
            </dd>
        </dl>

        <PhotoGallery
            owner-type="customer"
            :owner-id="customer.id"
            :photos="customer.photos ?? []"
            :can-edit="canEdit"
            :can-delete="canDelete"
            @changed="emit('refresh')"
        />

        <div class="flex flex-wrap gap-2">
            <Button v-if="hasLocation" as="a" :href="navUrl" target="_blank" variant="outline" size="sm"
                ><Navigation class="size-4" /> Navigasi</Button
            >
            <Button v-if="canEdit" variant="outline" size="sm" @click="emit('edit')"><Pencil class="size-4" /> Edit & lokasi</Button>
            <Button v-if="canEdit" variant="outline" size="sm" @click="emit('move')"><ArrowRightLeft class="size-4" /> Pindah ODP/port</Button>
        </div>
    </div>
</template>
