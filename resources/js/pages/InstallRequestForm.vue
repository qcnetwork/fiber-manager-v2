<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import NetworkMap from '@/components/map/NetworkMap.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { precisionWarning, resolveLocation } from '@/lib/coordinates';
import { currentPosition } from '@/lib/http';
import { compressImage } from '@/lib/image';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { CircleAlert, Crosshair, LoaderCircle, Send, TriangleAlert } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{
    packages: { id: number; label: string; category: string }[];
    configured: boolean;
    pricingError: string | null;
    initial: { lat: number | null; lng: number | null };
    submitterName: string;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Request Pemasangan', href: '/install-requests' },
    { title: 'Request baru', href: '/install-requests/create' },
];

const form = useForm({
    name: '',
    phone_wa: '',
    address: '',
    package: '',
    custom_mbps: '' as number | '',
    custom_price: '' as number | '',
    lat: null as number | null,
    lng: null as number | null,
    photo: null as File | null,
    email: '',
    province: '',
    city: '',
    district: '',
    village: '',
    note: '',
});

// ---- Package: grouped by QCNet category, plus a custom speed/price
const groups = computed(() => {
    const map = new Map<string, typeof props.packages>();
    for (const p of props.packages) map.set(p.category, [...(map.get(p.category) ?? []), p]);
    return [...map];
});
const rupiah = (n: number) => n.toLocaleString('id-ID');
const packageLabel = computed(() =>
    form.package === 'custom'
        ? `Paket Custom (${form.custom_mbps || '?'} Mbps) - Rp ${form.custom_price ? rupiah(Number(form.custom_price)) : '?'}/bln`
        : (props.packages.find((p) => String(p.id) === form.package)?.label ?? ''),
);

// ---- Location: map pin (drag or tap), GPS, or a pasted coordinate / Google Maps link
const mapRef = ref<InstanceType<typeof NetworkMap>>();
const pick = computed(() => (form.lat !== null && form.lng !== null ? { lat: form.lat, lng: form.lng } : null));
const view = (() => {
    const { lat, lng } = props.initial;
    if (lat !== null && lng !== null) return { center: [lat, lng] as [number, number], zoom: 18 };
    try {
        const saved = JSON.parse(localStorage.getItem('odp-coverage-view') ?? 'null');
        if (saved?.center && saved?.zoom) return saved as { center: [number, number]; zoom: number };
    } catch {
        // storage unavailable
    }
    return { center: [-2.5, 118] as [number, number], zoom: 5 };
})();

const locating = ref(false);
const locationError = ref('');
const warning = ref<string | null>(null);
const pasted = ref('');

function setPoint(lat: number, lng: number, fly = false) {
    form.lat = Number(lat.toFixed(7));
    form.lng = Number(lng.toFixed(7));
    locationError.value = '';
    if (fly) mapRef.value?.flyTo(lat, lng, 18);
}

// NetworkMap draws the pin only when `pick` changes, so the starting point is set once the map exists.
onMounted(() => props.initial.lat !== null && props.initial.lng !== null && setPoint(props.initial.lat, props.initial.lng));

function onMapPick(lat: number, lng: number) {
    warning.value = null;
    setPoint(lat, lng);
}

async function useGps() {
    locating.value = true;
    locationError.value = '';
    try {
        const pos = await currentPosition();
        warning.value = null;
        setPoint(pos.lat, pos.lng, true);
    } catch (e) {
        locationError.value = (e as Error).message;
    } finally {
        locating.value = false;
    }
}

async function usePasted() {
    if (!pasted.value.trim()) return;
    locating.value = true;
    locationError.value = '';
    try {
        const loc = await resolveLocation(pasted.value);
        if (!loc) throw new Error('Isi dengan koordinat (mis. -7.0429, 109.5813) atau link Google Maps.');
        warning.value = precisionWarning(loc.precision);
        pasted.value = '';
        setPoint(loc.lat, loc.lng, true);
    } catch (e) {
        locationError.value = (e as Error).message;
    } finally {
        locating.value = false;
    }
}

// ---- Photo: shrunk in the browser before upload
const photoPreview = ref<string | null>(null);
const compressing = ref(false);
async function onPhoto(event: Event) {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (photoPreview.value) URL.revokeObjectURL(photoPreview.value);
    photoPreview.value = null;
    form.photo = null;
    if (!file) return;
    compressing.value = true;
    form.photo = await compressImage(file);
    compressing.value = false;
    photoPreview.value = URL.createObjectURL(form.photo);
}
onBeforeUnmount(() => photoPreview.value && URL.revokeObjectURL(photoPreview.value));

// ---- Note for the technician, sent after the submitter's name
const sentAs = computed(() => (form.note.trim() ? `${props.submitterName} — ${form.note.trim()}` : props.submitterName));
// The general failure comes back under 'submit', which is not a form field.
const submitError = computed(() => (form.errors as Record<string, string | undefined>).submit);
const optionalErrors = computed(() => ['email', 'province', 'city', 'district', 'village', 'note'].some((k) => k in form.errors));

// ---- Review, then send
const reviewing = ref(false);
function review() {
    if (!pick.value) {
        locationError.value = 'Tentukan lokasi rumah pelanggan di peta, GPS, atau tempel koordinat.';
        return;
    }
    reviewing.value = true;
}

function send() {
    form.transform((data) => {
        if (data.package === 'custom') return data;
        const rest: Record<string, unknown> = { ...data };
        delete rest.custom_mbps;
        delete rest.custom_price;
        return rest;
    }).post(route('install-requests.store'), {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => (reviewing.value = false),
    });
}
</script>

<template>
    <Head title="Request baru" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="mx-auto flex w-full max-w-2xl flex-col gap-4 p-4" @submit.prevent="review">
            <h1 class="text-lg font-semibold">Request pemasangan baru</h1>

            <p
                v-if="!configured || pricingError"
                role="alert"
                class="flex gap-2 rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100"
            >
                <TriangleAlert class="size-4 shrink-0" />
                <span>{{
                    configured
                        ? `Daftar paket belum bisa diambil: ${pricingError}`
                        : 'Koneksi ke QCNet belum diatur. Hubungi admin; request belum bisa dikirim.'
                }}</span>
            </p>

            <div class="grid gap-1.5">
                <Label for="ir_name">Nama pelanggan</Label>
                <Input id="ir_name" v-model="form.name" required maxlength="100" autocomplete="off" />
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-1.5">
                <Label for="ir_phone">Nomor WA</Label>
                <Input id="ir_phone" v-model="form.phone_wa" required type="tel" inputmode="tel" placeholder="0812xxxxxxxx" autocomplete="off" />
                <InputError :message="form.errors.phone_wa" />
            </div>
            <div class="grid gap-1.5">
                <Label for="ir_address">Alamat</Label>
                <textarea
                    id="ir_address"
                    v-model="form.address"
                    required
                    maxlength="500"
                    rows="2"
                    class="w-full rounded-xl border border-input bg-card px-3 py-2 text-base focus-visible:border-ring focus-visible:ring-4 focus-visible:ring-ring/20 focus-visible:outline-hidden md:text-sm"
                />
                <InputError :message="form.errors.address" />
            </div>

            <div class="grid gap-1.5">
                <Label for="ir_package">Paket</Label>
                <NativeSelect id="ir_package" v-model="form.package" required>
                    <option value="" disabled>Pilih paket</option>
                    <optgroup v-for="[category, items] in groups" :key="category" :label="category">
                        <option v-for="p in items" :key="p.id" :value="String(p.id)">{{ p.label }}</option>
                    </optgroup>
                    <option value="custom">Paket Custom</option>
                </NativeSelect>
                <InputError :message="form.errors.package" />
            </div>
            <div v-if="form.package === 'custom'" class="grid grid-cols-2 gap-3">
                <div class="grid gap-1.5">
                    <Label for="ir_mbps">Kecepatan (Mbps)</Label>
                    <Input id="ir_mbps" v-model.number="form.custom_mbps" type="number" inputmode="numeric" min="1" max="10000" required />
                    <InputError :message="form.errors.custom_mbps" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="ir_price">Harga/bln (Rp)</Label>
                    <Input id="ir_price" v-model.number="form.custom_price" type="number" inputmode="numeric" min="1" required />
                    <InputError :message="form.errors.custom_price" />
                </div>
            </div>

            <fieldset class="grid gap-2 rounded-md border bg-card p-3">
                <div class="flex items-center justify-between gap-2">
                    <legend class="text-sm font-medium">Lokasi rumah</legend>
                    <Button type="button" variant="outline" size="sm" :disabled="locating" @click="useGps">
                        <LoaderCircle v-if="locating" class="size-4 animate-spin" />
                        <Crosshair v-else class="size-4" />
                        GPS
                    </Button>
                </div>
                <p class="text-xs text-muted-foreground">
                    Tap peta atau geser penanda, pakai GPS di lokasi, atau tempel koordinat / link Google Maps.
                </p>
                <div class="flex gap-2">
                    <Input
                        v-model="pasted"
                        class="h-9 min-w-0"
                        aria-label="Tempel koordinat atau link Google Maps"
                        placeholder="Tempel koordinat atau link Google Maps"
                        @keydown.enter.prevent="usePasted"
                    />
                    <Button type="button" variant="outline" size="sm" class="h-9 shrink-0" :disabled="locating || !pasted.trim()" @click="usePasted"
                        >Pakai</Button
                    >
                </div>
                <div class="relative h-64 overflow-hidden rounded-md border bg-card sm:h-80">
                    <NetworkMap
                        ref="mapRef"
                        :odcs="[]"
                        :odps="[]"
                        :cables="[]"
                        :draft="null"
                        :selected="null"
                        :pick="pick"
                        :nearest="null"
                        :center="view.center"
                        :zoom="view.zoom"
                        @click="onMapPick"
                        @pick-move="onMapPick"
                    />
                </div>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{ pick ? `Koordinat: ${pick.lat.toFixed(7)}, ${pick.lng.toFixed(7)}` : 'Belum ada titik lokasi.' }}
                </p>
                <p
                    v-if="warning"
                    class="flex gap-2 rounded-md border border-amber-400 bg-amber-50 p-2 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-100"
                >
                    <TriangleAlert class="size-4 shrink-0" />
                    <span>{{ warning }}</span>
                </p>
                <InputError :message="locationError || form.errors.lat || form.errors.lng" />
            </fieldset>

            <div class="grid gap-1.5">
                <Label for="ir_photo">Foto rumah</Label>
                <input
                    id="ir_photo"
                    type="file"
                    accept="image/*"
                    required
                    class="block w-full min-w-0 text-sm file:mr-3 file:rounded-md file:border file:border-input file:bg-background file:px-3 file:py-1.5 file:text-sm"
                    @change="onPhoto"
                />
                <p v-if="compressing" class="flex items-center gap-1 text-xs text-muted-foreground">
                    <LoaderCircle class="size-3.5 animate-spin" /> Mengecilkan foto…
                </p>
                <img v-if="photoPreview" :src="photoPreview" alt="Pratinjau foto rumah" class="h-24 w-24 rounded-md border bg-card object-cover" />
                <InputError :message="form.errors.photo" />
            </div>

            <div class="grid gap-1.5">
                <Label for="ir_note">Catatan untuk teknisi</Label>
                <Input id="ir_note" v-model="form.note" maxlength="200" placeholder="Opsional, mis. rumah cat hijau dekat masjid" />
                <p class="text-xs break-words text-muted-foreground">Dikirim sebagai: {{ sentAs }}</p>
                <InputError :message="form.errors.note" />
            </div>

            <details class="rounded-md border bg-card p-3" :open="optionalErrors">
                <summary class="cursor-pointer text-sm font-medium">Data tambahan (opsional)</summary>
                <div class="mt-3 grid gap-3">
                    <div class="grid gap-1.5">
                        <Label for="ir_email">Email</Label>
                        <Input id="ir_email" v-model="form.email" type="email" autocomplete="off" />
                        <InputError :message="form.errors.email" />
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="ir_province">Provinsi</Label>
                            <Input id="ir_province" v-model="form.province" maxlength="100" />
                            <InputError :message="form.errors.province" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="ir_city">Kota/Kabupaten</Label>
                            <Input id="ir_city" v-model="form.city" maxlength="100" />
                            <InputError :message="form.errors.city" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="ir_district">Kecamatan</Label>
                            <Input id="ir_district" v-model="form.district" maxlength="100" />
                            <InputError :message="form.errors.district" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="ir_village">Desa/Kelurahan</Label>
                            <Input id="ir_village" v-model="form.village" maxlength="100" />
                            <InputError :message="form.errors.village" />
                        </div>
                    </div>
                </div>
            </details>

            <p
                v-if="submitError"
                role="alert"
                class="flex gap-2 rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-100"
            >
                <CircleAlert class="size-4 shrink-0" />
                <span>{{ submitError }}</span>
            </p>

            <Button type="submit" class="h-11" :disabled="form.processing || compressing || !configured">Periksa &amp; kirim</Button>
        </form>

        <Dialog :open="reviewing" @update:open="(open) => !form.processing && (reviewing = open)">
            <DialogContent class="max-h-[90svh] overflow-y-auto sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Periksa sebelum kirim</DialogTitle>
                    <DialogDescription>Request yang sudah terkirim tidak bisa diubah dari sini.</DialogDescription>
                </DialogHeader>
                <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
                    <dt class="text-muted-foreground">Nama</dt>
                    <dd class="break-words">{{ form.name }}</dd>
                    <dt class="text-muted-foreground">WA</dt>
                    <dd class="break-words">{{ form.phone_wa }}</dd>
                    <dt class="text-muted-foreground">Alamat</dt>
                    <dd class="break-words">{{ form.address }}</dd>
                    <dt class="text-muted-foreground">Paket</dt>
                    <dd class="break-words">{{ packageLabel }}</dd>
                    <dt class="text-muted-foreground">Koordinat</dt>
                    <dd class="tabular-nums">{{ pick ? `${pick.lat.toFixed(7)}, ${pick.lng.toFixed(7)}` : '-' }}</dd>
                    <dt class="text-muted-foreground">Catatan</dt>
                    <dd class="break-words">{{ sentAs }}</dd>
                </dl>
                <DialogFooter class="gap-2">
                    <Button type="button" variant="outline" :disabled="form.processing" @click="reviewing = false">Ubah</Button>
                    <Button type="button" :disabled="form.processing || !configured" @click="send">
                        <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                        <Send v-else class="size-4" />
                        Kirim
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
