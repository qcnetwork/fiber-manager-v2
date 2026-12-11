<script setup lang="ts">
import { Input } from '@/components/ui/input';
import { getJson } from '@/lib/http';
import type { TicketingCustomer } from '@/types';
import { watchDebounced } from '@vueuse/core';
import { LoaderCircle } from '@lucide/vue';
import { onMounted, ref } from 'vue';

/** Search of Ticketing customers that are not in FiberMap yet; emits the one chosen. */
const props = defineProps<{ initialQuery?: string }>();
const emit = defineEmits<{ pick: [customer: TicketingCustomer] }>();

const query = ref(props.initialQuery ?? '');
const results = ref<TicketingCustomer[]>([]);
const configured = ref(true);
const loading = ref(false);
const failed = ref(false);
let request = 0;

async function search() {
    const id = ++request;
    loading.value = true;
    failed.value = false;
    try {
        const data = await getJson<{ configured: boolean; customers: TicketingCustomer[] }>(route('ticketing-customers.index'), {
            q: query.value.trim(),
        });
        if (id !== request) return; // an older search finishing last
        configured.value = data.configured;
        results.value = data.customers;
    } catch {
        if (id === request) failed.value = true;
    } finally {
        if (id === request) loading.value = false;
    }
}

watchDebounced(query, search, { debounce: 300 });
onMounted(search);
</script>

<template>
    <div class="flex flex-col gap-2">
        <div class="relative">
            <Input v-model="query" type="search" placeholder="Cari ID, nama, WA atau alamat di Ticketing…" aria-label="Cari pelanggan Ticketing" />
            <LoaderCircle v-if="loading" class="absolute top-2.5 right-2.5 size-4 animate-spin text-muted-foreground" />
        </div>
        <p v-if="failed" class="text-xs text-red-600">Pencarian gagal, coba lagi.</p>
        <ul v-else-if="results.length" class="max-h-64 divide-y overflow-y-auto rounded-md border bg-card">
            <li v-for="c in results" :key="c.ticketing_id">
                <button type="button" class="flex w-full flex-col items-start px-3 py-2 text-left hover:bg-muted" @click="emit('pick', c)">
                    <span class="text-sm font-medium"
                        >{{ c.name }} <span class="font-mono text-xs font-normal text-muted-foreground">{{ c.ticketing_id }}</span></span
                    >
                    <span class="text-xs break-words text-muted-foreground">
                        {{ [c.phone, c.address].filter(Boolean).join(' · ') || '—' }}<template v-if="c.lat === null"> · belum ada titik</template>
                    </span>
                </button>
            </li>
        </ul>
        <p v-else-if="!loading" class="text-xs text-muted-foreground">
            <template v-if="!configured && !query">Sinkron Ticketing belum diatur; isi data pelanggan secara manual.</template>
            <template v-else>Tidak ada pelanggan Ticketing yang cocok dan belum terpasang di FiberMap.</template>
        </p>
    </div>
</template>
