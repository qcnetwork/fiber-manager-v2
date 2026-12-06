import type { LiveIncident, LiveTicket, TicketStage } from '@/types';

/** Gangguan red, PSB blue; gamas orange. */
export const KIND_COLORS = { GANGGUAN: '#dc2626', PSB: '#2563eb' } as const;
export const GAMAS_COLOR = '#ea580c';

export const kindLabels = { GANGGUAN: 'Gangguan', PSB: 'PSB' } as const;

export const stageLabels: Record<TicketStage, string> = {
    cs: 'CS',
    noc: 'Helpdesk / NOC',
    teknisi: 'Teknisi',
    gamas: 'Gamas',
    pending: 'Pending',
    lain: 'Lainnya',
};

// Lucide icons (ISC), inlined: markers are plain HTML strings, not Vue components.
const GLYPHS: Record<TicketStage, string> = {
    cs: '<path d="M3 11h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-5Zm0 0a9 9 0 1 1 18 0m0 0v5a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3Z"/><path d="M21 16v2a4 4 0 0 1-4 4h-5"/>',
    noc: '<path d="M12 17v4"/><path d="m14.305 7.53.923-.382"/><path d="m15.228 4.852-.923-.383"/><path d="m16.852 3.228-.383-.924"/><path d="m16.852 8.772-.383.923"/><path d="m19.148 3.228.383-.924"/><path d="m19.53 9.696-.382-.924"/><path d="m20.772 4.852.924-.383"/><path d="m20.772 7.148.924.383"/><path d="M22 13v2a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7"/><path d="M8 21h8"/><circle cx="18" cy="6" r="3"/>',
    teknisi:
        '<path d="M10 10V5a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v5"/><path d="M14 6a6 6 0 0 1 6 6v3"/><path d="M4 15v-3a6 6 0 0 1 6-6"/><rect x="2" y="15" width="20" height="4" rx="1"/>',
    gamas: '<path d="M7 18v-6a5 5 0 1 1 10 0v6"/><path d="M5 21a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-1a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2z"/><path d="M21 12h1"/><path d="M18.5 4.5 18 5"/><path d="M2 12h1"/><path d="M12 2v1"/><path d="m4.929 4.929.707.707"/><path d="M12 12v6"/>',
    pending: '<line x1="9" x2="9" y1="17" y2="7"/><line x1="15" x2="15" y1="17" y2="7"/>',
    lain: '<path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
};

/** The stage icon as an inline SVG, for markers, popups and the panel. */
export function stageSvg(stage: TicketStage, size = 14): string {
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${GLYPHS[stage]}</svg>`;
}

/** "5 mnt lalu", "2 jam lalu", "3 hari lalu". */
export function ticketAge(iso: string | null, now = Date.now()): string {
    if (!iso) return '';
    const minutes = Math.max(0, Math.round((now - new Date(iso).getTime()) / 60000));
    if (minutes < 1) return 'baru saja';
    if (minutes < 60) return `${minutes} mnt lalu`;
    const hours = Math.floor(minutes / 60);
    if (hours < 24) return `${hours} jam lalu`;
    return `${Math.floor(hours / 24)} hari lalu`;
}

/** Ticketing's workflow order, so the list reads from the newest step to the last one. */
export const STATUS_ORDER = [
    'PROSES_CS',
    'ANTRIAN_HELPDESK',
    'HELPDESK_CEK',
    'CEK_ULANG',
    'ANTRIAN_TEKNISI',
    'PERBAIKAN',
    'MENUNGGU_KONFIRMASI',
    'GAMAS',
    'PENDING',
    'PSB_CEK_LOKASI',
    'PSB_ANTRIAN_SURVEY',
    'PSB_SURVEY',
    'PSB_ANTRIAN_PASANG',
    'PSB_PEMASANGAN',
    'PSB_KONFIRMASI',
];
export const statusRank = (status: string) => {
    const i = STATUS_ORDER.indexOf(status);
    return i === -1 ? STATUS_ORDER.length : i;
};

/** What the ticket list and the map show; shared, so hiding a status in the list hides it on the map too. */
export interface TicketFilter {
    kind: LiveTicket['kind'] | null;
    stage: TicketStage | null;
    status: string | null;
    onSite: boolean;
    q: string;
}

export const emptyTicketFilter = (): TicketFilter => ({ kind: null, stage: null, status: null, onSite: false, q: '' });

export const ticketFilterActive = (f: TicketFilter) => !!(f.kind || f.stage || f.status || f.onSite || f.q.trim());

export function ticketMatches(t: LiveTicket, f: TicketFilter): boolean {
    if (f.kind && t.kind !== f.kind) return false;
    if (f.stage && t.stage !== f.stage) return false;
    if (f.status && t.status !== f.status) return false;
    if (f.onSite && !t.on_site) return false;
    const term = f.q.trim().toLowerCase();
    if (!term) return true;
    return [t.number, t.customer_name, t.customer_code, t.status_label, t.odp, t.category, ...t.technicians]
        .filter(Boolean)
        .some((v) => v!.toLowerCase().includes(term));
}

/** Gamas stay visible unless the filter asks for something they cannot match. */
export function incidentMatches(g: LiveIncident, f: TicketFilter): boolean {
    if (f.kind === 'PSB' || (f.stage && f.stage !== 'gamas') || (f.status && f.status !== 'GAMAS')) return false;
    if (f.onSite && !g.on_site) return false;
    const term = f.q.trim().toLowerCase();
    return !term || [g.number, g.title, g.area, ...g.technicians].filter(Boolean).some((v) => v!.toLowerCase().includes(term));
}

/** "Teknisi di lokasi 40 mnt", from the moment the crew pressed Mulai Perbaikan. */
export function onSiteFor(iso: string | null, now = Date.now()): string {
    if (!iso) return 'Teknisi di lokasi';
    const age = ticketAge(iso, now);
    return age === 'baru saja' ? 'Teknisi baru tiba' : `Teknisi di lokasi ${age.replace(' lalu', '')}`;
}

/** A ticket open longer than this is "tertahan" (held up): flagged on the monitoring page. */
export const LATE_HOURS = 24;
export const ticketHours = (iso: string | null, now = Date.now()) => (iso ? (now - new Date(iso).getTime()) / 3_600_000 : 0);
export const isLate = (t: Pick<LiveTicket, 'created_at'>, now = Date.now()) => ticketHours(t.created_at, now) >= LATE_HOURS;

export type TicketSort = 'status' | 'baru' | 'lama';
export const TICKET_SORT_KEY = 'tickets.sort';

/** The remembered list order, shared by the map panel and the monitoring page. */
export function readTicketSort(): TicketSort {
    try {
        const saved = localStorage.getItem(TICKET_SORT_KEY);
        return saved === 'baru' || saved === 'lama' ? saved : 'status';
    } catch {
        return 'status';
    }
}
export function saveTicketSort(value: TicketSort) {
    try {
        localStorage.setItem(TICKET_SORT_KEY, value);
    } catch {
        // Private window: the choice just isn't remembered.
    }
}

const byTime = (a: LiveTicket, b: LiveTicket) => (a.created_at ?? '').localeCompare(b.created_at ?? '');

/** Workflow order; within a status the crew on site first, then high priority, then the oldest. */
export function compareTickets(sort: TicketSort) {
    return (a: LiveTicket, b: LiveTicket) => {
        if (sort === 'baru') return byTime(b, a);
        if (sort === 'lama') return byTime(a, b);
        return (
            statusRank(a.status) - statusRank(b.status) ||
            Number(b.on_site) - Number(a.on_site) ||
            Number(b.priority === 'TINGGI') - Number(a.priority === 'TINGGI') ||
            byTime(a, b)
        );
    };
}

/** Statuses present in the list, in Ticketing's workflow order, with how many tickets each: the status filter's options. */
export function presentStatuses(tickets: LiveTicket[]) {
    const seen = new Map<string, { status: string; label: string; count: number }>();
    for (const t of tickets) {
        const s = seen.get(t.status) ?? { status: t.status, label: t.status_label, count: 0 };
        s.count++;
        seen.set(t.status, s);
    }
    return [...seen.values()].sort((a, b) => statusRank(a.status) - statusRank(b.status));
}
