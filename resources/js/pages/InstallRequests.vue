<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Plus, TriangleAlert } from '@lucide/vue';
import { watchDebounced } from '@vueuse/core';
import { reactive } from 'vue';

interface InstallRequest {
    id: number;
    qcnet_id: number;
    name: string;
    phone_wa: string;
    package_name: string;
    address: string;
    status: string;
    status_note: string | null;
    status_updated_at: string | null;
    submitted_by_name: string;
    created_at: string;
}

const props = defineProps<{
    requests: {
        data: InstallRequest[];
        current_page: number;
        last_page: number;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { q?: string; user_id?: number | string };
    users: { id: number; name: string }[];
    showSubmitter: boolean;
    syncError: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Request Pemasangan', href: '/install-requests' }];

// ---- Filters as query parameters, kept when paging
const form = reactive({
    q: props.filters.q ?? '',
    user_id: props.filters.user_id ? Number(props.filters.user_id) : null,
});

function apply() {
    const query = Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null));
    router.get(route('install-requests.index'), query, { preserveState: true, preserveScroll: true, replace: true });
}

watchDebounced(() => form.q, apply, { debounce: 400 });

// ---- Display
const formatTime = (iso: string) =>
    new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

// QCNet status text is free-form; colour by keyword, neutral otherwise.
function statusClass(status: string) {
    const s = status.toLowerCase();
    if (/pending|menunggu|proses/.test(s)) return 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-100';
    if (/tolak|reject|batal|cancel/.test(s)) return 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200';
    if (/selesai|done|aktif|approve|terpasang|success/.test(s)) return 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200';
    return 'bg-muted text-muted-foreground';
}
</script>

<template>
    <Head title="Request Pemasangan" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-1 flex-col gap-4 p-4">
            <div class="flex items-center justify-between gap-2">
                <h1 class="text-lg font-semibold">Request Pemasangan</h1>
                <Button as-child>
                    <Link :href="route('install-requests.create')"><Plus class="size-4" /> Request baru</Link>
                </Button>
            </div>

            <p
                v-if="syncError"
                role="alert"
                class="flex gap-2 rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100"
            >
                <TriangleAlert class="size-4 shrink-0" />
                <span>{{ syncError }}</span>
            </p>

            <div class="grid gap-2" :class="showSubmitter ? 'sm:grid-cols-[1fr_14rem]' : ''">
                <Input v-model="form.q" type="search" aria-label="Cari nama atau nomor WA" placeholder="Cari nama / nomor WA…" class="h-10" />
                <NativeSelect v-if="showSubmitter" v-model="form.user_id" aria-label="Didaftarkan oleh" @change="apply">
                    <option :value="null">Didaftarkan oleh: semua</option>
                    <option v-for="user in users" :key="user.id" :value="user.id">{{ user.name }}</option>
                </NativeSelect>
            </div>

            <Card class="py-0">
                <CardContent class="p-0">
                    <ul v-if="requests.data.length" class="divide-y">
                        <li v-for="r in requests.data" :key="r.id" class="flex flex-col gap-1 px-4 py-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium break-words">{{ r.name }}</span>
                                <span class="rounded px-1.5 py-0.5 text-xs font-medium" :class="statusClass(r.status)">{{ r.status }}</span>
                            </div>
                            <div class="text-sm break-words text-muted-foreground">{{ r.phone_wa }} · {{ r.package_name }}</div>
                            <p v-if="r.status_note" class="text-sm break-words">{{ r.status_note }}</p>
                            <div class="text-xs text-muted-foreground">
                                #{{ r.qcnet_id }} · {{ formatTime(r.created_at)
                                }}<template v-if="showSubmitter"> · oleh {{ r.submitted_by_name }}</template>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="p-6 text-center text-sm text-muted-foreground">Belum ada request.</p>
                </CardContent>
            </Card>

            <div v-if="requests.last_page > 1" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="text-muted-foreground"
                    >Halaman {{ requests.current_page }} dari {{ requests.last_page }} · {{ requests.total }} request</span
                >
                <div class="flex gap-2">
                    <Button as-child variant="outline" size="sm" :disabled="!requests.prev_page_url">
                        <component :is="requests.prev_page_url ? Link : 'span'" :href="requests.prev_page_url ?? undefined" preserve-scroll>
                            <ChevronLeft class="size-4" /> Sebelumnya
                        </component>
                    </Button>
                    <Button as-child variant="outline" size="sm" :disabled="!requests.next_page_url">
                        <component :is="requests.next_page_url ? Link : 'span'" :href="requests.next_page_url ?? undefined">
                            Berikutnya <ChevronRight class="size-4" />
                        </component>
                    </Button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
