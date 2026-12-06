import { getJson } from '@/lib/http';
import type { LiveTickets } from '@/types';
import { useDocumentVisibility, useIntervalFn } from '@vueuse/core';
import { onMounted, ref, watch } from 'vue';

export const TICKET_POLL_MS = 60_000;

/**
 * Running tickets from Ticketing (FiberMap caches them for a minute), polled every minute
 * while `active()` holds and the browser tab is visible. `now` ticks with the poll, to repaint the ages.
 */
export function useLiveTickets(active: () => boolean = () => true) {
    const data = ref<LiveTickets | null>(null);
    const loading = ref(false);
    const now = ref(Date.now());
    const visibility = useDocumentVisibility();
    const wanted = () => active() && visibility.value === 'visible';

    async function load() {
        if (loading.value) return;
        loading.value = true;
        try {
            data.value = await getJson<LiveTickets>(route('map.tickets'));
        } catch {
            // Keep what is shown; the next poll tries again.
        } finally {
            loading.value = false;
            now.value = Date.now();
        }
    }

    useIntervalFn(() => {
        now.value = Date.now();
        if (wanted()) load();
    }, TICKET_POLL_MS);

    /** Loads straight away when wanted and the data is older than a poll; call it when `active()` turns on. */
    function refreshIfOld() {
        const age = data.value?.fetched_at ? Date.now() - new Date(data.value.fetched_at).getTime() : Infinity;
        if (wanted() && age >= TICKET_POLL_MS) load();
    }
    watch(visibility, refreshIfOld);
    onMounted(() => {
        if (wanted()) load();
    });

    return { data, loading, now, load, refreshIfOld };
}
