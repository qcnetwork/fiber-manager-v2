<script setup lang="ts">
import { applyInitial, useApproval } from '@/composables/useApproval';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cableTypes, endLabel, formatLength, pathLength } from '@/lib/cables';
import { tubeSizes } from '@/lib/cores';
import type { Area, Cable, CableEndpoint, CableStopDraft, CableType, LatLng } from '@/types';
import { useForm } from '@inertiajs/vue3';
import { LoaderCircle, Undo2, X } from '@lucide/vue';
import { computed, watch } from 'vue';
import MapHint from './MapHint.vue';

const props = defineProps<{
    cable: Cable | null;
    path: LatLng[];
    from: CableEndpoint | null;
    to: CableEndpoint | null;
    stops: CableStopDraft[];
    areas: Area[];
    canChooseArea: boolean;
    defaultAreaId: number | null;
    /** Values of a technician's request an approver edits before approving it. */
    initial?: Record<string, unknown> | null;
    changeRequestId?: number | null;
    /** The technician's own draft being changed. */
    draftId?: number | null;
}>();

const emit = defineEmits<{
    undo: [];
    clear: [];
    saved: [];
    cancel: [];
}>();

const isNew = !props.cable;
const defaultCores: Record<CableType, number> = { feeder: 48, distribusi: 12, drop: 1 };

const form = useForm({
    area_id: props.cable?.area_id ?? props.defaultAreaId,
    code: props.cable?.code ?? '',
    type: (props.cable?.type ?? 'distribusi') as CableType,
    cores: props.cable?.cores ?? 12,
    tube_size: props.cable?.tube_size ?? 12,
    status: props.cable?.status ?? 'aktif',
    notes: props.cable?.notes ?? '',
    change_request_id: props.changeRequestId ?? null,
    draft_id: props.draftId ?? null,
});
applyInitial(form, props.initial);

// Suggest the usual core count when the type changes on a new cable.
watch(
    () => form.type,
    (type) => {
        if (isNew) form.cores = defaultCores[type];
    },
);

// A tube can't hold more cores than the cable has; growing a small cable goes back to the usual 12 per tube.
watch(
    () => form.cores,
    (cores, previous) => {
        if (form.tube_size > cores || (previous !== undefined && form.tube_size === previous && cores > previous)) {
            form.tube_size = Math.min(cores, 12);
        }
    },
);

const length = computed(() => pathLength(props.path));

// Only drop cables run to a customer's house: a new cable attached to one becomes a drop cable.
const endsAtCustomer = computed(() => props.from?.type === 'customer' || props.to?.type === 'customer');
watch(endsAtCustomer, (atCustomer) => {
    if (atCustomer && isNew) form.type = 'drop';
});

function submit() {
    const options = { preserveScroll: true, preserveState: true, onSuccess: () => emit('saved') };

    form.transform((data) => ({
        ...data,
        path: props.path,
        from_type: props.from?.type ?? null,
        from_id: props.from?.id ?? null,
        to_type: props.to?.type ?? null,
        to_id: props.to?.id ?? null,
        stops: props.stops.map(({ vertex, type, id }) => ({ vertex, type, id })),
    }));

    if (isNew) form.post(route('cables.store'), options);
    else form.put(route('cables.update', { cable: props.cable!.id }), options);
}

const errors = computed(() => form.errors as Record<string, string>);
const endError = computed(
    () =>
        errors.value.from_id ||
        errors.value.to_id ||
        errors.value.from_type ||
        errors.value.to_type ||
        Object.entries(errors.value).find(([key]) => key.startsWith('stops'))?.[1],
);
const { needsApproval } = useApproval();
</script>

<template>
    <form class="flex flex-col gap-4" @submit.prevent="submit">
        <div class="flex items-center justify-between">
            <h2 class="text-lg font-semibold">{{ isNew ? 'Gambar jalur kabel' : 'Edit jalur kabel' }}</h2>
            <Button type="button" variant="ghost" size="icon" @click="emit('cancel')"><X class="size-4" /></Button>
        </div>

        <MapHint title="Cara menggambar kabel">
            <ul class="list-disc space-y-0.5 pl-4">
                <li>Klik peta untuk menambah titik jalur (ikuti jalan/tiang).</li>
                <li>
                    Klik di dekat POP/ODC/ODP: pilih disambung ke aset itu atau jadi titik biasa. Aset yang disambung di tengah jalur tercatat sebagai
                    titik sambung yang dilewati.
                </li>
                <li>Geser titik untuk memindah (kalau dilepas dekat aset, akan ditanya lagi), klik titik untuk menghapusnya.</li>
                <li>Untuk menambah titik di tengah kabel, geser atau klik kotak samar di tengah tiap ruas.</li>
            </ul>
        </MapHint>

        <div class="rounded-md border bg-card p-3 text-sm">
            <div class="flex items-baseline justify-between">
                <span class="text-muted-foreground">Panjang</span>
                <span class="text-xl font-semibold tabular-nums">{{ formatLength(length) }}</span>
            </div>
            <div class="mt-1 text-xs text-muted-foreground">{{ path.length }} titik</div>
            <div class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                <span class="text-muted-foreground">Dari</span>
                <span class="font-medium">{{ from ? endLabel(from.type, from.code) : '— titik bebas —' }}</span>
                <template v-if="stops.length">
                    <span class="text-muted-foreground">Lewat</span>
                    <span class="font-medium">{{ stops.map((s) => endLabel(s.type, s.code)).join(' → ') }}</span>
                </template>
                <span class="text-muted-foreground">Ke</span>
                <span class="font-medium">{{ to ? endLabel(to.type, to.code) : '— titik bebas —' }}</span>
            </div>
            <div class="mt-3 flex gap-2">
                <Button type="button" variant="outline" size="sm" :disabled="!path.length" @click="emit('undo')">
                    <Undo2 class="size-4" /> Batalkan titik
                </Button>
                <Button type="button" variant="outline" size="sm" :disabled="!path.length" @click="emit('clear')">Ulang dari awal</Button>
            </div>
            <InputError class="mt-2" :message="errors.path || endError" />
        </div>

        <div v-if="canChooseArea" class="grid gap-1.5">
            <Label for="cable_area">Area</Label>
            <NativeSelect id="cable_area" v-model="form.area_id" required>
                <option v-for="area in areas" :key="area.id" :value="area.id">{{ area.name }} ({{ area.code }})</option>
            </NativeSelect>
            <InputError :message="form.errors.area_id" />
        </div>

        <div class="grid grid-cols-2 gap-3">
            <div class="grid gap-1.5">
                <Label for="cable_type">Jenis kabel</Label>
                <NativeSelect id="cable_type" v-model="form.type">
                    <option v-for="(t, key) in cableTypes" :key="key" :value="key">{{ t.label }}</option>
                </NativeSelect>
                <InputError :message="form.errors.type" />
            </div>
            <div class="grid gap-1.5">
                <Label for="cable_cores">Jumlah core</Label>
                <NativeSelect id="cable_cores" v-model.number="form.cores">
                    <option v-for="c in [1, 2, 4, 6, 8, 12, 24, 48, 72, 96, 144, 288]" :key="c" :value="c">{{ c }} core</option>
                </NativeSelect>
                <InputError :message="form.errors.cores" />
            </div>
        </div>

        <div v-if="form.cores > 1" class="grid gap-1.5">
            <Label for="cable_tube_size">Isi core per tube</Label>
            <NativeSelect id="cable_tube_size" v-model.number="form.tube_size">
                <option v-for="t in tubeSizes.filter((t) => t <= form.cores)" :key="t" :value="t">
                    {{ t }} core/tube ({{ Math.ceil(form.cores / t) }} tube)
                </option>
            </NativeSelect>
            <p class="text-xs text-muted-foreground">Menentukan warna tube dan warna core di daftar core.</p>
            <InputError :message="form.errors.tube_size" />
        </div>

        <div class="grid grid-cols-2 gap-3">
            <div class="grid gap-1.5">
                <Label for="cable_code">Kode (opsional)</Label>
                <Input id="cable_code" v-model="form.code" placeholder="FDR-BDG-01" />
                <InputError :message="form.errors.code" />
            </div>
            <div class="grid gap-1.5">
                <Label for="cable_status">Status</Label>
                <NativeSelect id="cable_status" v-model="form.status">
                    <option value="aktif">Aktif</option>
                    <option value="rencana">Rencana</option>
                    <option value="rusak">Rusak</option>
                </NativeSelect>
            </div>
        </div>

        <div class="grid gap-1.5">
            <Label for="cable_notes">Catatan</Label>
            <textarea
                id="cable_notes"
                v-model="form.notes"
                rows="2"
                class="rounded-xl border border-input bg-card px-3 py-2 text-sm focus-visible:border-ring focus-visible:ring-4 focus-visible:ring-ring/20 focus-visible:outline-hidden"
            />
            <InputError :message="form.errors.notes" />
        </div>

        <div class="flex gap-2">
            <Button type="submit" class="flex-1" :disabled="form.processing || path.length < 2">
                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                {{ needsApproval ? 'Simpan draft' : 'Simpan kabel' }}
            </Button>
            <Button type="button" variant="outline" @click="emit('cancel')">Batal</Button>
        </div>
    </form>
</template>
