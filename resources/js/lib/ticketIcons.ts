import L from '@/lib/leaflet';
import { GAMAS_COLOR, KIND_COLORS, stageSvg } from '@/lib/tickets';
import type { LiveTicket } from '@/types';

const ticketIcons = new Map<string, L.DivIcon>();

/**
 * Ticket marker (see map-icons.css): a disc in the kind color with the stage icon; dashed while queued,
 * pulsing for high priority. Icons are shared per look. `offset` (pixels) moves the icon off its point, for tickets at one spot.
 */
export function ticketIcon(
    ticket: Pick<LiveTicket, 'kind' | 'stage' | 'queued' | 'priority' | 'on_site'>,
    selected = false,
    offset: [number, number] = [0, 0],
): L.DivIcon {
    const [dx, dy] = offset.map(Math.round);
    const urgent = ticket.priority === 'TINGGI';
    const key = `${ticket.kind}|${ticket.stage}|${ticket.queued}|${urgent}|${selected}|${ticket.on_site}|${dx},${dy}`;
    let icon = ticketIcons.get(key);
    if (!icon) {
        const size = selected ? 34 : 28;
        const classes = ['ticket-pin', ticket.queued && 'is-queued', urgent && 'is-urgent', selected && 'is-selected', ticket.on_site && 'is-on-site']
            .filter(Boolean)
            .join(' ');
        icon = L.divIcon({
            className: 'net-icon ticket-icon',
            html: `<div class="${classes}" style="--c:${KIND_COLORS[ticket.kind]}">${stageSvg(ticket.stage, selected ? 18 : 15)}</div>`,
            iconSize: [size, size],
            iconAnchor: [size / 2 - dx, size / 2 - dy],
        });
        ticketIcons.set(key, icon);
    }
    return icon;
}

/** Gamas marker: an orange octagon with the number of tickets in it; a green tick once the crew is on site. */
export function incidentIcon(count: number, onSite = false): L.DivIcon {
    return L.divIcon({
        className: 'net-icon ticket-icon',
        html: `<div class="gamas-wrap${onSite ? ' is-on-site' : ''}"><div class="gamas-pin" style="--c:${GAMAS_COLOR}">${stageSvg('gamas', 16)}<span>${count}</span></div></div>`,
        iconSize: [40, 40],
        iconAnchor: [20, 20],
    });
}
