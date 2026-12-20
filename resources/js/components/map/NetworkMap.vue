<script setup lang="ts">
import L, {
    baseLayers,
    cableStyle,
    cableTypes,
    formatLength,
    jointIcon,
    odcIcon,
    odpIcon,
    linkedVertexIcon,
    midpointIcon,
    pickIcon,
    popIcon,
    vertexIcon,
} from '@/lib/leaflet';
import type {
    CableEndKind,
    CableLine,
    CustomerMarker,
    JointMarker,
    LatLng,
    LiveIncident,
    LiveTicket,
    MapItemKind,
    OdcMarker,
    OdpAlert,
    OdpMarker,
    PopMarker,
} from '@/types';
import { incidentIcon, ticketIcon } from '@/lib/ticketIcons';
import { kindLabels, onSiteFor, stageLabels, stageSvg, ticketAge, GAMAS_COLOR, KIND_COLORS } from '@/lib/tickets';
import { endLabel, jointTypes } from '@/lib/cables';
import type { MapLayerPrefs, MapLayerToggle, MapView, MonitoringLayerToggle } from '@/lib/mapLayers';
import { BAD_RX_COLOR, formatDbm, ONU_ONLINE, onuStatusColor, type OdpOutage, type OnuMapItem } from '@/lib/onus';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

type DraftLink = { kind: CableEndKind; id: number };

const props = defineProps<{
    odcs: OdcMarker[];
    odps: OdpMarker[];
    cables: CableLine[];
    selected: { kind: MapItemKind; id: number } | null;
    /** Path of the cable being drawn; while set, map clicks add vertices and existing cables ignore clicks. */
    draft: LatLng[] | null;
    /** Per draft vertex: whether it is attached to a POP/ODC/ODP. */
    draftLinks?: boolean[];
    pick: { lat: number; lng: number } | null;
    nearest: { lat: number; lng: number; radius: number; results: { lat: number; lng: number; route?: [number, number][] | null }[] } | null;
    center: [number, number];
    zoom: number;
    /** Start with the cable layer unticked; it can still be switched on from the layer menu. */
    hideCables?: boolean;
    /** Customers in view; only fetched while the "Pelanggan" layer is switched on. */
    customers?: CustomerMarker[];
    /** The customer open in the panel, shown even while the customer layer is off. */
    customerFocus?: { lat: number; lng: number; odp_latlng: [number, number] | null } | null;
    /** POPs in view; only the network map passes them (adds the "POP" layer). */
    pops?: PopMarker[];
    /** Existing assets a draft changes (orange) or removes (red). */
    changeMarks?: { lat: number | null; lng: number | null; path: LatLng[] | null; action: string; label: string }[];
    /** Joint boxes and rosettes in view; only the network map passes them (adds the "Joint/Roset" layer). */
    joints?: JointMarker[];
    /** Layers ticked when the map opens (the user's Pengaturan → Peta); built-in defaults when absent. */
    layers?: MapLayerPrefs;
    /**
     * Infrastruktur (default) or Monitoring: each mode offers its own layers with its own ticks; monitoring fades the base map
     * and the network (see map-icons.css) so tickets stand out, and never shows joints or guide lines.
     */
    view?: MapView;
    /** Tickets in progress in Ticketing; only the network map passes them (adds the "Tiket berjalan" layer in monitoring mode). */
    tickets?: LiveTicket[];
    incidents?: LiveIncident[];
    /** ODPs with several open gangguan tickets, ringed in red. */
    odpAlerts?: OdpAlert[];
    /** Customers whose ONU is LOS, weak or went down recently (NMS); only the network map passes them (adds the "ONU bermasalah" layer). */
    onuProblems?: OnuMapItem[];
    /** Customers whose ONU has been Dying Gasp / Offline for longer; with onuProblems adds the "ONU mati lama" layer. */
    onuOld?: OnuMapItem[];
    /** ODPs where several customers went LOS recently, ringed with a dashed line. */
    onuOutages?: OdpOutage[];
    /** Received power below this (dBm) is a bad signal. */
    badRx?: number;
}>();

const DEFAULT_ON: Record<MapLayerToggle, boolean> = {
    cables: true,
    pops: true,
    odcs: true,
    odps: true,
    joints: true,
    links: false,
    customers: false,
    cluster: true,
};

const MONITORING_ON: Record<MonitoringLayerToggle, boolean> = {
    tickets: true,
    onus: true,
    onus_old: false,
    cables: true,
    pops: true,
    odcs: false,
    odps: true,
    customers: false,
};

const emit = defineEmits<{
    bounds: [bbox: string, center: [number, number], zoom: number];
    select: [kind: MapItemKind, id: number];
    click: [lat: number, lng: number];
    pickMove: [lat: number, lng: number];
    /** A vertex dropped somewhere new; `link` is the asset the user chose to attach it to, if any. */
    draftMove: [index: number, lat: number, lng: number, link: DraftLink | null];
    /** A click near an asset while drawing, after the user chose whether to attach it. */
    draftAdd: [lat: number, lng: number, link: DraftLink | null];
    /** A new vertex placed between two existing ones, ending up at `index`. */
    draftInsert: [index: number, lat: number, lng: number, link: DraftLink | null];
    draftRemove: [index: number];
    customersToggle: [visible: boolean];
    onuOldToggle: [visible: boolean];
}>();

const el = ref<HTMLDivElement>();

let map: L.Map;
let resizeObserver: ResizeObserver;
const popLayer = L.layerGroup();
const jointLayer = L.layerGroup();
const odcLayer = L.layerGroup();
// The "ODP" overlay holds either the clustered or the plain group; the "Kelompokkan ODP" toggle swaps them.
const odpLayer = L.layerGroup();
const odpClusterGroup = L.markerClusterGroup({ disableClusteringAtZoom: 17, maxClusterRadius: 50, showCoverageOnHover: false });
const odpPlainGroup = L.layerGroup();
/** Only a switch in the layer menu: on the map while ODPs are clustered, never holds markers. */
const clusterToggle = L.layerGroup();
const CLUSTER_KEY = 'map.clusterOdp';

function readClusterPreference(): boolean {
    try {
        return localStorage.getItem(CLUSTER_KEY) !== '0';
    } catch {
        return true;
    }
}

// The network map starts from the user's setting; pages without one remember the last choice in this browser.
let clusterOdps = props.layers ? props.layers.cluster : readClusterPreference();
odpLayer.addLayer(clusterOdps ? odpClusterGroup : odpPlainGroup);

function setClusterOdps(on: boolean) {
    if (on === clusterOdps) return;
    clusterOdps = on;
    try {
        localStorage.setItem(CLUSTER_KEY, on ? '1' : '0');
    } catch {
        // Private window or blocked storage: the choice just isn't remembered.
    }
    odpLayer.clearLayers();
    odpLayer.addLayer(on ? odpClusterGroup : odpPlainGroup);
    renderAssets();
}

const odpTarget = () => (clusterOdps ? odpClusterGroup : odpPlainGroup);

const linkLayer = L.layerGroup();
const cableLayer = L.layerGroup();
// Canvas with a hit tolerance so thin cable lines are easy to tap on a phone.
const cableRenderer = L.canvas({ tolerance: 8 });
const draftLayer = L.layerGroup();
/** Marks on existing assets a technician's draft changes or removes. */
const changeLayer = L.layerGroup();
const pickLayer = L.layerGroup();
const nearestLayer = L.layerGroup();
// Customers can number in the thousands: drawn on canvas, and the layer starts switched off.
const customerLayer = L.layerGroup();
// Same canvas as the cables: with two canvases stacked, the top one swallows every click meant for the other.
const customerRenderer = cableRenderer;
const customerFocusLayer = L.layerGroup();
// Live tickets, gamas and the red rings on ODPs with several open tickets.
const ticketMarkerGroup = L.layerGroup();
const odpAlertGroup = L.layerGroup();
const ticketLayer = L.layerGroup([odpAlertGroup, ticketMarkerGroup]);
const ticketMarkers = new Map<string, L.Marker>();
// ONUs down or weak (NMS) and the dashed rings on ODPs where several went LOS; SVG, so recent ones can pulse.
const onuMarkerGroup = L.layerGroup();
const onuOutageGroup = L.layerGroup();
const onuLayer = L.layerGroup([onuOutageGroup, onuMarkerGroup]);
const onuOldLayer = L.layerGroup();
let myLocation: L.CircleMarker | null = null;

const isSelected = (kind: MapItemKind, id: number) => props.selected?.kind === kind && props.selected.id === id;

// Everything typed by people (names, codes) goes through this before it lands in tooltip/popup HTML.
const escapeHtml = (text: string) => text.replace(/[&<>"']/g, (ch) => `&#${ch.charCodeAt(0)};`);

/** Drafts are drawn faded and labelled until they are approved. */
const DRAFT_OPACITY = 0.55;
const draftTag = (item: { draft?: boolean }) => (item.draft ? '<span style="color:#c2410c;font-weight:600">DRAFT</span> · ' : '');

function renderChangeMarks() {
    changeLayer.clearLayers();
    for (const mark of props.changeMarks ?? []) {
        const color = mark.action === 'deleted' ? '#dc2626' : '#ea580c';
        const tip = `<span style="color:${color};font-weight:600">DRAFT ${mark.action === 'deleted' ? 'hapus' : 'ubah'}</span> · ${escapeHtml(mark.label)}`;
        if (mark.path?.length) {
            L.polyline(mark.path, { color, weight: 6, opacity: 0.5, dashArray: '4 8', interactive: false }).addTo(changeLayer);
        }
        if (mark.lat !== null && mark.lng !== null) {
            L.circleMarker([mark.lat, mark.lng], { radius: 16, color, weight: 3, dashArray: '4 4', fill: false, interactive: false })
                .bindTooltip(tip, { permanent: false, direction: 'top', offset: [0, -16] })
                .addTo(changeLayer);
        }
    }
}

function renderAssets() {
    popLayer.clearLayers();
    odcLayer.clearLayers();
    odpClusterGroup.clearLayers();
    odpPlainGroup.clearLayers();
    linkLayer.clearLayers();

    for (const pop of props.pops ?? []) {
        L.marker([pop.lat, pop.lng], { icon: popIcon(isSelected('pop', pop.id)), zIndexOffset: 2000 })
            .bindTooltip(`<b>${escapeHtml(pop.name)}</b><br>${pop.olts_count} OLT · port PON ${pop.ports_used}/${pop.ports_total}`, {
                direction: 'top',
                offset: [0, -14],
            })
            .on('click', (e) => onAssetClick(e, 'pop', pop.id))
            .addTo(popLayer);
    }

    for (const odc of props.odcs) {
        L.marker([odc.lat, odc.lng], {
            icon: odcIcon(odc.status, isSelected('odc', odc.id)),
            zIndexOffset: 1000,
            opacity: odc.draft ? DRAFT_OPACITY : 1,
        })
            .bindTooltip(`${draftTag(odc)}<b>${escapeHtml(odc.code)}</b><br>${odc.odps_count} ODP`, { direction: 'top', offset: [0, -10] })
            .on('click', (e) => onAssetClick(e, 'odc', odc.id))
            .addTo(odcLayer);

        if (odc.pop_latlng) {
            L.polyline([odc.pop_latlng, [odc.lat, odc.lng]], {
                color: '#0f172a',
                weight: 1.5,
                opacity: 0.5,
                dashArray: '2 6',
                interactive: false,
                className: 'net-link',
            }).addTo(linkLayer);
        }
    }

    for (const odp of props.odps) {
        L.marker([odp.lat, odp.lng], { icon: odpIcon(odp, isSelected('odp', odp.id)), opacity: odp.draft ? DRAFT_OPACITY : 1 })
            .bindTooltip(`${draftTag(odp)}<b>${escapeHtml(odp.code)}</b><br>Port ${odp.used_ports}/${odp.capacity} terpakai`, {
                direction: 'top',
                offset: [0, -8],
            })
            .on('click', (e) => onAssetClick(e, 'odp', odp.id))
            .addTo(odpTarget());

        if (odp.odc_latlng) {
            L.polyline([odp.odc_latlng, [odp.lat, odp.lng]], {
                color: '#1d4ed8',
                weight: 1.5,
                opacity: 0.6,
                dashArray: '4 4',
                interactive: false,
                className: 'net-link',
            }).addTo(linkLayer);
        }
    }

    jointLayer.clearLayers();
    for (const joint of props.joints ?? []) {
        L.marker([joint.lat, joint.lng], {
            icon: jointIcon(joint.type, joint.status, isSelected('joint', joint.id)),
            zIndexOffset: 500,
            opacity: joint.draft ? DRAFT_OPACITY : 1,
        })
            .bindTooltip(`${draftTag(joint)}<b>${escapeHtml(joint.code)}</b><br>${jointTypes[joint.type]?.label ?? 'Joint'}`, {
                direction: 'top',
                offset: [0, -8],
            })
            .on('click', (e) => onAssetClick(e, 'joint', joint.id))
            .addTo(jointLayer);
    }
}

// ---- Zoomed out the map only keeps the big picture (see map-icons.css): icons shrink, joints and guide lines hide,
// and only feeder cables are drawn. The layer switches are untouched; details come back when zooming in.
/** At or below this zoom (a whole city) only feeders are drawn and icons are smallest. */
const FAR_ZOOM = 12;
/** From this zoom on everything is shown at full size. */
const DETAIL_ZOOM = 14;
let zoomedFar = false;

function applyZoomLevel() {
    const z = map.getZoom();
    const far = z <= FAR_ZOOM;
    el.value?.classList.toggle('map-zoom-far', far);
    el.value?.classList.toggle('map-zoom-mid', !far && z < DETAIL_ZOOM);
    if (far !== zoomedFar) {
        zoomedFar = far;
        renderCables();
        renderOnus();
        renderOnuOld();
    }
}

/** Cables drawn now: zoomed far out only the feeders, plus the selected one and everything while drawing. */
const visibleCables = () => (zoomedFar && !props.draft ? props.cables.filter((c) => c.type === 'feeder' || isSelected('cable', c.id)) : props.cables);

function renderCables() {
    cableLayer.clearLayers();

    for (const cable of visibleCables()) {
        const selected = isSelected('cable', cable.id);
        const line = L.polyline(cable.path, {
            ...cableStyle(cable, selected),
            // Monitoring: thin grey lines, only a backdrop for the tickets (the selected one keeps its color).
            ...(props.view === 'monitoring' && !selected ? { color: '#64748b', weight: cable.type === 'feeder' ? 2.5 : 1.5, opacity: 0.45 } : {}),
            ...(cable.draft ? { dashArray: '10 8', opacity: 0.9 } : {}),
            interactive: !props.draft,
            renderer: cableRenderer,
            bubblingMouseEvents: false,
        })
            .bindTooltip(
                `${draftTag(cable)}<b>${escapeHtml(cable.code ?? 'Kabel ' + cableTypes[cable.type]?.label)}</b><br>${cable.cores} core · ${formatLength(cable.length_m)}`,
                { sticky: true },
            )
            .on('click', (e) => onCableClick(e, cable))
            .addTo(cableLayer);

        if (selected) line.bringToFront();
    }
    // Customer and ONU dots share the canvas; keep them above the lines so they stay clickable where a cable passes.
    for (const group of [customerLayer, onuOldLayer, onuMarkerGroup]) group.eachLayer((layer) => (layer as L.Path).bringToFront());
}

/** Pixels from the click within which another cable counts as passing through the same spot. */
const CABLE_HIT_PX = 12;

function cablesAt(point: L.Point): CableLine[] {
    return visibleCables().filter((cable) => {
        const pts = cable.path.map((p) => map.latLngToContainerPoint(p));
        return pts.some((p, i) => i > 0 && L.LineUtil.pointToSegmentDistance(point, pts[i - 1], p) <= CABLE_HIT_PX);
    });
}

const cableLabel = (cable: CableLine) => cable.code ?? 'Kabel ' + (cableTypes[cable.type]?.label ?? cable.type);

/**
 * Cables often share a route; a click there opens a list of every cable under the pointer instead of picking the topmost one.
 */
function onCableClick(e: L.LeafletMouseEvent, cable: CableLine) {
    const hits = cablesAt(e.containerPoint);
    if (hits.length <= 1) {
        emit('select', 'cable', cable.id);
        return;
    }

    const list = document.createElement('div');
    list.className = 'flex flex-col gap-0.5';
    list.innerHTML = `<div class="mb-1 text-xs font-semibold text-gray-600">${hits.length} kabel di titik ini</div>`;
    const popup = L.popup({ closeButton: true, autoPan: true, maxWidth: 260 });

    for (const hit of hits) {
        const type = cableTypes[hit.type] ?? cableTypes.distribusi;
        const status = hit.status === 'aktif' ? '' : ` · ${hit.status}`;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'flex w-full items-center gap-2 rounded px-1.5 py-1 text-left hover:bg-gray-100';
        button.innerHTML =
            `<span class="h-1.5 w-5 shrink-0 rounded-full" style="background:${hit.status === 'rusak' ? '#7c3aed' : type.color}"></span>` +
            `<span class="min-w-0"><span class="block truncate font-semibold">${escapeHtml(cableLabel(hit))}</span>` +
            `<span class="block text-xs text-gray-500">${type.label} · ${hit.cores} core · ${formatLength(hit.length_m)}${status}</span></span>`;
        button.addEventListener('click', () => {
            map.closePopup(popup);
            emit('select', 'cable', hit.id);
        });
        list.appendChild(button);
    }

    popup.setLatLng(e.latlng).setContent(list).openOn(map);
}

const CUSTOMER_COLOR = '#0d9488';
const customerLabel = (c: { name: string; customer_code: string | null }) => (c.customer_code ? `${c.name} (${c.customer_code})` : c.name);

function renderCustomers() {
    customerLayer.clearLayers();

    for (const c of props.customers ?? []) {
        if (c.odp_latlng) {
            L.polyline([c.odp_latlng, [c.lat, c.lng]], {
                color: '#64748b',
                weight: 1,
                opacity: 0.6,
                interactive: false,
                renderer: customerRenderer,
            }).addTo(customerLayer);
        }
        L.circleMarker([c.lat, c.lng], {
            radius: 5,
            color: '#fff',
            weight: 1.5,
            // Monitoring: the ONU's status (gray = no ONU found in the NMS).
            fillColor: currentView() === 'monitoring' ? (c.onu ? onuColor(c.onu.status_code, c.onu.rx_power) : NO_ONU_COLOR) : CUSTOMER_COLOR,
            fillOpacity: 1,
            renderer: customerRenderer,
            bubblingMouseEvents: false,
        })
            .bindTooltip(`<b>${escapeHtml(c.name)}</b>${c.customer_code ? '<br>' + escapeHtml(c.customer_code) : ''}`, { direction: 'top' })
            .on('click', (e) => onAssetClick(e, 'customer', c.id))
            .addTo(customerLayer);
    }
}

function renderCustomerFocus() {
    customerFocusLayer.clearLayers();
    const c = props.customerFocus;
    if (!c) return;

    if (c.odp_latlng) {
        L.polyline([c.odp_latlng, [c.lat, c.lng]], { color: CUSTOMER_COLOR, weight: 3, dashArray: '6 4', interactive: false }).addTo(
            customerFocusLayer,
        );
    }
    // Monitoring: a ring only, so the ONU status marker underneath stays visible.
    const style =
        currentView() === 'monitoring'
            ? { radius: 13, color: CUSTOMER_COLOR, weight: 3, fill: false }
            : { radius: 9, color: '#fff', weight: 3, fillColor: CUSTOMER_COLOR, fillOpacity: 1 };
    L.circleMarker([c.lat, c.lng], { ...style, interactive: false }).addTo(customerFocusLayer);
}

function ticketPopup(t: LiveTicket): HTMLElement {
    const box = document.createElement('div');
    box.className = 'flex max-w-[260px] flex-col gap-1 text-[13px]';
    const color = KIND_COLORS[t.kind];
    const people = [t.technicians.length ? `Teknisi: ${t.technicians.join(', ')}` : null, t.helpdesk ? `Helpdesk: ${t.helpdesk}` : null]
        .filter(Boolean)
        .map((line) => escapeHtml(line!))
        .join('<br>');
    const network = t.odp
        ? `FiberMap: <b>${escapeHtml(t.odp)}</b>${t.port ? ` port ${t.port}` : ''}`
        : t.ticketing_odp
          ? `ODP di Ticketing: ${escapeHtml(t.ticketing_odp)}`
          : '';
    box.innerHTML =
        `<div class="flex items-center gap-1.5"><span class="inline-flex size-5 items-center justify-center rounded-full text-white" style="background:${color}">${stageSvg(t.stage, 12)}</span>` +
        `<b>${escapeHtml(t.number)}</b><span class="text-xs text-gray-500">${kindLabels[t.kind]}</span></div>` +
        `<div><span class="font-medium" style="color:${color}">${escapeHtml(t.status_label)}</span> · ${stageLabels[t.stage]}${t.priority === 'TINGGI' ? ' · <b class="text-red-600">Prioritas tinggi</b>' : ''}</div>` +
        `<div class="font-medium">${escapeHtml(t.customer_name ?? 'Tanpa nama')}${t.customer_code ? ` <span class="font-mono text-xs text-gray-500">${escapeHtml(t.customer_code)}</span>` : ''}</div>` +
        (t.category || t.complaint
            ? `<div class="text-gray-600">${t.category ? `<b>${escapeHtml(t.category)}</b>` : ''}${t.category && t.complaint ? ': ' : ''}${escapeHtml(t.complaint ?? '')}</div>`
            : '') +
        (t.on_site ? `<div class="font-medium text-green-700">● ${escapeHtml(onSiteFor(t.on_site_since))}</div>` : '') +
        (t.incident ? `<div style="color:${GAMAS_COLOR}">Bagian dari gamas <b>${escapeHtml(t.incident)}</b></div>` : '') +
        (people ? `<div class="text-xs text-gray-600">${people}</div>` : '') +
        (network ? `<div class="text-xs">${network}</div>` : '') +
        `<div class="text-xs text-gray-500">Dibuat ${escapeHtml(ticketAge(t.created_at))}</div>`;

    if (t.customer_id) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'mt-1 rounded border border-gray-300 px-2 py-1 text-left text-xs font-medium hover:bg-gray-100';
        button.textContent = 'Buka pelanggan di FiberMap';
        button.addEventListener('click', () => {
            map.closePopup();
            emit('select', 'customer', t.customer_id!);
        });
        box.appendChild(button);
    }
    return box;
}

/** Several tickets at one spot (a customer with two tickets) are spread on a small circle, so each stays clickable. */
const SPREAD_PX = 18;

function renderTickets() {
    // A poll redraws every marker: reopen the popup that was open, so it doesn't vanish each minute.
    let openNumber: string | null = null;
    ticketMarkers.forEach((marker, number) => {
        if (marker.isPopupOpen()) openNumber = number;
    });
    ticketMarkerGroup.clearLayers();
    ticketMarkers.clear();

    for (const incident of props.incidents ?? []) {
        if (incident.lat === null || incident.lng === null) continue;
        const marker = L.marker([incident.lat, incident.lng], { icon: incidentIcon(incident.ticket_count, incident.on_site), zIndexOffset: 2600 })
            .bindTooltip(`<b>Gamas ${escapeHtml(incident.number)}</b><br>${escapeHtml(incident.title)}`, { direction: 'top', offset: [0, -18] })
            .bindPopup(
                `<div class="flex max-w-[260px] flex-col gap-1 text-[13px]"><b style="color:${GAMAS_COLOR}">Gamas ${escapeHtml(incident.number)}</b>` +
                    `<div class="font-medium">${escapeHtml(incident.title)}</div>` +
                    `<div>${escapeHtml(incident.status_label)} · ${incident.ticket_count} tiket</div>` +
                    (incident.on_site ? `<div class="font-medium text-green-700">${escapeHtml(onSiteFor(incident.on_site_since))}</div>` : '') +
                    (incident.cause ? `<div class="text-gray-600">Penyebab: ${escapeHtml(incident.cause)}</div>` : '') +
                    (incident.technicians.length
                        ? `<div class="text-xs text-gray-600">Teknisi: ${escapeHtml(incident.technicians.join(', '))}</div>`
                        : '') +
                    `<div class="text-xs text-gray-500">Dibuat ${escapeHtml(ticketAge(incident.created_at))}</div></div>`,
            )
            .addTo(ticketMarkerGroup);
        ticketMarkers.set(incident.number, marker);
    }

    const atSpot = new Map<string, LiveTicket[]>();
    for (const t of props.tickets ?? []) {
        if (t.lat === null || t.lng === null) continue;
        const key = `${t.lat.toFixed(5)},${t.lng.toFixed(5)}`;
        atSpot.set(key, [...(atSpot.get(key) ?? []), t]);
    }
    for (const group of atSpot.values()) {
        group.forEach((t, i) => {
            const offset: [number, number] =
                group.length > 1
                    ? [Math.cos((2 * Math.PI * i) / group.length) * SPREAD_PX, Math.sin((2 * Math.PI * i) / group.length) * SPREAD_PX]
                    : [0, 0];
            const marker = L.marker([t.lat!, t.lng!], { icon: ticketIcon(t, false, offset), zIndexOffset: 2500, bubblingMouseEvents: false })
                .bindTooltip(`<b>${escapeHtml(t.number)}</b> · ${escapeHtml(t.status_label)}<br>${escapeHtml(t.customer_name ?? '')}`, {
                    direction: 'top',
                    offset: [offset[0], offset[1] - 14],
                })
                .bindPopup(() => ticketPopup(t), { maxWidth: 280, offset: [offset[0], offset[1]] })
                .addTo(ticketMarkerGroup);
            ticketMarkers.set(t.number, marker);
        });
    }

    if (openNumber) ticketMarkers.get(openNumber)?.openPopup();
}

/** Red ring around ODPs in view with several open gangguan tickets: the fault may be at the ODP or upstream. */
function renderOdpAlerts() {
    odpAlertGroup.clearLayers();
    const odps = new Map(props.odps.map((odp) => [odp.id, odp]));
    for (const alert of props.odpAlerts ?? []) {
        const odp = odps.get(alert.odp_id);
        if (!odp) continue;
        L.circleMarker([odp.lat, odp.lng], {
            radius: 17,
            color: '#dc2626',
            weight: 3,
            fill: false,
            interactive: false,
            className: 'odp-alert-ring',
        }).addTo(odpAlertGroup);
    }
}

// ---- ONU status from the NMS (Monitoring mode)
const NO_ONU_COLOR = '#94a3b8';
const onuColor = (code: number, rx: number | null) =>
    code === ONU_ONLINE && rx !== null && rx < (props.badRx ?? -27) ? BAD_RX_COLOR : onuStatusColor(code);

/** Drawing order and size of an ONU problem: weak signal at the bottom and smallest, LOS above, recent on top. */
function onuRank(o: OnuMapItem): { rank: number; radius: number } {
    if (o.recent) return { rank: 3, radius: 8 };
    if (o.status_code === 2) return { rank: 2, radius: 6 };
    if (o.status_code === ONU_ONLINE) return { rank: 0, radius: 4.5 };
    return { rank: 1, radius: 5 };
}

function onuTooltip(o: OnuMapItem, color: string): string {
    const weak = o.status_code === ONU_ONLINE;
    const since = o.status_changed_at && !weak ? ` · ${ticketAge(o.status_changed_at)}` : '';
    return (
        `<b>${escapeHtml(o.name)}</b>${o.customer_code ? ' · ' + escapeHtml(o.customer_code) : ''}<br>` +
        `<span style="color:${color};font-weight:600">${weak ? 'Redaman buruk' : escapeHtml(o.status)}</span>` +
        ` · ${formatDbm(o.rx_power)}${since}`
    );
}

/**
 * Customers whose ONU is LOS, weak or went down recently. Drawn on the cables' canvas (light even with thousands);
 * only the recent ones are SVG, so they can pulse. Zoomed far out only LOS and recent ones are shown, so the city
 * view stays readable.
 */
function renderOnus() {
    onuMarkerGroup.clearLayers();
    const items = (props.onuProblems ?? [])
        .filter((o) => !zoomedFar || o.recent || o.status_code === 2)
        .map((o) => ({ o, ...onuRank(o) }))
        .sort((a, b) => a.rank - b.rank);
    for (const { o, radius } of items) {
        const color = onuColor(o.status_code, o.rx_power);
        L.circleMarker([o.lat, o.lng], {
            radius,
            color: '#fff',
            weight: o.recent ? 2 : 1.5,
            fillColor: color,
            fillOpacity: o.status_code === ONU_ONLINE ? 0.85 : 1,
            className: o.recent ? 'onu-recent' : undefined,
            renderer: o.recent ? undefined : cableRenderer,
            bubblingMouseEvents: false,
        })
            .bindTooltip(onuTooltip(o, color), { direction: 'top' })
            .on('click', (e) => onAssetClick(e, 'customer', o.customer_id))
            .addTo(onuMarkerGroup);
    }
}

/** "ONU mati lama": Dying Gasp / Offline for longer (mostly customers who left), small and faint, hidden far out. */
function renderOnuOld() {
    onuOldLayer.clearLayers();
    if (zoomedFar) return;
    for (const o of props.onuOld ?? []) {
        const color = onuColor(o.status_code, o.rx_power);
        L.circleMarker([o.lat, o.lng], {
            radius: 3.5,
            color: '#fff',
            weight: 1,
            fillColor: color,
            fillOpacity: 0.55,
            renderer: cableRenderer,
            bubblingMouseEvents: false,
        })
            .bindTooltip(onuTooltip(o, color), { direction: 'top' })
            .on('click', (e) => onAssetClick(e, 'customer', o.customer_id))
            .addTo(onuOldLayer);
    }
}
/** Dashed red ring around ODPs in view where several customers went LOS recently. */
function renderOnuOutages() {
    onuOutageGroup.clearLayers();
    const odps = new Map(props.odps.map((odp) => [odp.id, odp]));
    for (const outage of props.onuOutages ?? []) {
        const odp = odps.get(outage.odp_id);
        if (!odp) continue;
        L.circleMarker([odp.lat, odp.lng], {
            radius: 22,
            color: '#dc2626',
            weight: 2.5,
            dashArray: '5 4',
            fill: false,
            interactive: false,
        }).addTo(onuOutageGroup);
    }
}

function renderDraft() {
    draftLayer.clearLayers();
    const path = props.draft;
    map.getContainer().style.cursor = path ? 'crosshair' : '';
    renderCables(); // toggles whether existing cables take clicks
    if (!path) return;

    L.polyline(path, { color: '#e11d48', weight: 4, dashArray: '6 6', interactive: false }).addTo(draftLayer);

    path.forEach(([lat, lng], index) => {
        const linked = props.draftLinks?.[index] ?? false;
        L.marker([lat, lng], {
            icon: linked ? linkedVertexIcon : vertexIcon,
            draggable: true,
            zIndexOffset: 3000,
            title: linked ? 'Tersambung ke aset · geser untuk melepas, klik untuk menghapus' : 'Geser untuk memindah, klik untuk menghapus titik',
        })
            .on('dragend', (e) => placeDraftPoint((e.target as L.Marker).getLatLng(), (lat, lng, link) => emit('draftMove', index, lat, lng, link)))
            .on('click', () => emit('draftRemove', index))
            .addTo(draftLayer);
    });

    // A faint handle halfway along each segment: drag it (or tap it) to add a point in the middle of the cable.
    path.forEach(([lat, lng], index) => {
        if (index === path.length - 1) return;
        const [nextLat, nextLng] = path[index + 1];
        const middle = L.latLng((lat + nextLat) / 2, (lng + nextLng) / 2);
        L.marker(middle, { icon: midpointIcon, draggable: true, zIndexOffset: 2900, title: 'Geser atau klik untuk menambah titik di sini' })
            .on('dragend', (e) =>
                placeDraftPoint((e.target as L.Marker).getLatLng(), (lat, lng, link) => emit('draftInsert', index + 1, lat, lng, link)),
            )
            .on('click', () => emit('draftInsert', index + 1, middle.lat, middle.lng, null))
            .addTo(draftLayer);
    });
}

/**
 * Settles a dragged draft point: next to an asset it asks whether to attach (closing the question leaves a plain point
 * where it was dropped); elsewhere it is a plain point.
 */
function placeDraftPoint(pos: L.LatLng, apply: (lat: number, lng: number, link: DraftLink | null) => void) {
    const candidates = assetsNear(map.latLngToContainerPoint(pos));
    if (!candidates.length) {
        apply(pos.lat, pos.lng, null);
        return;
    }
    chooseLink(
        pos,
        candidates,
        (link) => apply(pos.lat, pos.lng, link),
        () => apply(pos.lat, pos.lng, null),
    );
}

function renderPick() {
    pickLayer.clearLayers();
    if (!props.pick) return;

    L.marker([props.pick.lat, props.pick.lng], { icon: pickIcon, draggable: true, zIndexOffset: 2000 })
        .on('dragend', (e) => {
            const { lat, lng } = (e.target as L.Marker).getLatLng();
            emit('pickMove', lat, lng);
        })
        .addTo(pickLayer);
}

function renderNearest() {
    nearestLayer.clearLayers();
    const n = props.nearest;
    if (!n) return;

    L.circle([n.lat, n.lng], { radius: n.radius, color: '#e11d48', weight: 1, fillOpacity: 0.06, interactive: false }).addTo(nearestLayer);
    L.marker([n.lat, n.lng], { icon: pickIcon, interactive: false }).addTo(nearestLayer);

    // The road path when there is one, else a straight line.
    n.results.forEach((odp, i) => {
        const path: L.LatLngExpression[] = odp.route?.length
            ? odp.route
            : [
                  [n.lat, n.lng],
                  [odp.lat, odp.lng],
              ];
        L.polyline(path, {
            color: i === 0 ? '#e11d48' : '#fb7185',
            weight: i === 0 ? 4 : 1.5,
            dashArray: i === 0 ? undefined : '3 5',
            interactive: false,
        }).addTo(nearestLayer);
    });
}

const SNAP_PX = 20;

type Candidate = DraftLink & { label: string; dist: number };

/**
 * POPs/ODCs/ODPs within reach of a point on screen, nearest first; exact hits on a marker are hard on a phone.
 */
function assetsNear(point: L.Point): Candidate[] {
    const found: Candidate[] = [];
    const consider = (kind: CableEndKind, asset: { id: number; lat: number; lng: number }, code: string) => {
        const dist = map.latLngToContainerPoint([asset.lat, asset.lng]).distanceTo(point);
        if (dist <= SNAP_PX) found.push({ kind, id: asset.id, label: endLabel(kind, code), dist });
    };
    props.pops?.forEach((pop) => consider('pop', pop, pop.name));
    props.odcs.forEach((odc) => consider('odc', odc, odc.code));
    props.odps.forEach((odp) => consider('odp', odp, odp.code));
    props.joints?.forEach((joint) => consider('joint', joint, joint.code));
    // Customers only while their layer is shown: the end of a drop cable.
    if (map.hasLayer(customerLayer)) props.customers?.forEach((c) => consider('customer', c, customerLabel(c)));
    return found.sort((a, b) => a.dist - b.dist);
}

/**
 * Asks whether a cable point near an asset is attached to it (and to which one, when several are close) or is a plain point.
 * `onDismiss` runs when the popup is closed without an answer.
 */
function chooseLink(at: L.LatLng, candidates: Candidate[], onChoose: (link: DraftLink | null) => void, onDismiss?: () => void) {
    let answered = false;
    const popup = L.popup({ closeButton: true, autoPan: true, maxWidth: 280 });
    const box = document.createElement('div');
    box.className = 'flex flex-col gap-1';
    box.innerHTML = `<div class="mb-0.5 text-xs font-semibold text-gray-600">Titik ini dekat aset. Sambungkan kabel?</div>`;

    const option = (html: string, className: string, link: DraftLink | null) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = `w-full rounded px-2 py-1.5 text-left text-sm ${className}`;
        button.innerHTML = html;
        button.addEventListener('click', () => {
            answered = true;
            map.closePopup(popup);
            onChoose(link);
        });
        box.appendChild(button);
    };

    for (const c of candidates) {
        option(`Sambungkan ke <b>${escapeHtml(c.label)}</b>`, 'bg-green-600 font-medium text-white hover:bg-green-700', { kind: c.kind, id: c.id });
    }
    option('Titik biasa, tidak disambung', 'border border-gray-300 hover:bg-gray-100', null);

    popup.on('remove', () => {
        if (!answered) onDismiss?.();
    });
    popup.setLatLng(at).setContent(box).openOn(map);
}

/**
 * A click on a POP/ODC/ODP marker selects it, except while drawing a cable: then it asks whether to attach the cable there.
 */
function onAssetClick(e: L.LeafletMouseEvent, kind: CableEndKind, id: number) {
    if (!props.draft) {
        emit('select', kind, id);
        return;
    }
    const at = e.latlng;
    chooseLink(at, assetsNear(e.containerPoint), (link) => emit('draftAdd', at.lat, at.lng, link));
}

// ---- Modes: each one offers its own overlays in the layer menu and remembers its own ticks while the page is open,
// starting from the user's settings. Switching swaps the layers on the map and rebuilds the menu.
let bases: ReturnType<typeof baseLayers>;
let layerControl: L.Control.Layers | null = null;
let switchingView = false;

type LayerKey = MapLayerToggle | MonitoringLayerToggle;
type ViewLayer = { label: string; key: LayerKey; layer: L.Layer };

const ticks: Record<MapView, Partial<Record<LayerKey, boolean>>> = {
    infra: Object.fromEntries((Object.keys(DEFAULT_ON) as MapLayerToggle[]).map((key) => [key, props.layers?.[key] ?? DEFAULT_ON[key]])),
    monitoring: Object.fromEntries(
        (Object.keys(MONITORING_ON) as MonitoringLayerToggle[]).map((key) => [key, props.layers?.monitoring?.[key] ?? MONITORING_ON[key]]),
    ),
};
// A page that hides cables (the coverage map) starts without them.
if (props.hideCables) ticks.infra.cables = false;

/** The overlays a mode offers, in menu order; the network map passes POPs, joints, customers and tickets, other pages don't. */
function viewLayers(view: MapView): ViewLayer[] {
    const list: (ViewLayer | false)[] =
        view === 'monitoring'
            ? [
                  !!props.tickets && { label: 'Tiket berjalan', key: 'tickets', layer: ticketLayer },
                  !!props.onuProblems && { label: 'ONU bermasalah', key: 'onus', layer: onuLayer },
                  !!props.onuProblems && { label: 'ONU mati lama', key: 'onus_old', layer: onuOldLayer },
                  { label: 'Kabel', key: 'cables', layer: cableLayer },
                  !!props.pops && { label: 'POP', key: 'pops', layer: popLayer },
                  { label: 'ODC', key: 'odcs', layer: odcLayer },
                  { label: 'ODP', key: 'odps', layer: odpLayer },
                  !!props.customers && { label: 'Pelanggan', key: 'customers', layer: customerLayer },
              ]
            : [
                  { label: 'Kabel', key: 'cables', layer: cableLayer },
                  { label: 'ODC', key: 'odcs', layer: odcLayer },
                  { label: 'ODP', key: 'odps', layer: odpLayer },
                  { label: 'Garis bantu', key: 'links', layer: linkLayer },
                  !!props.pops && { label: 'POP', key: 'pops', layer: popLayer },
                  !!props.joints && { label: 'Joint/Roset', key: 'joints', layer: jointLayer },
                  !!props.customers && { label: 'Pelanggan', key: 'customers', layer: customerLayer },
              ];
    return list.filter((item): item is ViewLayer => !!item);
}

const currentView = (): MapView => props.view ?? 'infra';

function applyView() {
    const view = currentView();
    const offered = viewLayers(view);
    switchingView = true;
    layerControl?.remove();
    for (const layer of [cableLayer, odcLayer, odpLayer, linkLayer, popLayer, jointLayer, customerLayer, ticketLayer, onuLayer, onuOldLayer]) {
        const item = offered.find((o) => o.layer === layer);
        const on = !!item && !!ticks[view][item.key];
        if (on && !map.hasLayer(layer)) layer.addTo(map);
        if (!on && map.hasLayer(layer)) layer.remove();
    }
    const overlays: Record<string, L.Layer> = Object.fromEntries(offered.map((o) => [o.label, o.layer]));
    overlays['Kelompokkan ODP'] = clusterToggle;
    layerControl = L.control.layers(bases, overlays, { position: 'topright' }).addTo(map);
    switchingView = false;

    el.value?.classList.toggle('map-monitoring', view === 'monitoring');
    emit('customersToggle', map.hasLayer(customerLayer));
    emit('onuOldToggle', map.hasLayer(onuOldLayer));
    renderCables();
    renderCustomers();
    renderCustomerFocus();
}

/** A tick in the layer menu (or a layer switched on by the code): remembered for the current mode. */
function onOverlayChange(layer: L.Layer, on: boolean) {
    if (switchingView) return;
    if (layer === clusterToggle) return setClusterOdps(on);
    const item = viewLayers(currentView()).find((o) => o.layer === layer);
    if (item) ticks[currentView()][item.key] = on;
    if (layer === customerLayer) emit('customersToggle', on);
    if (layer === onuOldLayer) emit('onuOldToggle', on);
}

function emitBounds() {
    const center = map.getCenter();
    emit('bounds', map.getBounds().pad(0.2).toBBoxString(), [center.lat, center.lng], map.getZoom());
}

onMounted(() => {
    map = L.map(el.value!, { center: props.center, zoom: props.zoom });
    bases = baseLayers();
    zoomedFar = map.getZoom() <= FAR_ZOOM;
    applyZoomLevel();
    map.on('zoomend', applyZoomLevel);

    (props.layers?.base === 'satelit' ? bases.Satelit : bases.Peta).addTo(map);
    [changeLayer, customerFocusLayer, draftLayer, pickLayer, nearestLayer].forEach((layer) => layer.addTo(map));
    if (clusterOdps) clusterToggle.addTo(map);
    applyView();
    map.on('overlayadd', (e) => onOverlayChange(e.layer, true));
    map.on('overlayremove', (e) => onOverlayChange(e.layer, false));
    L.control.scale({ imperial: false, position: 'bottomleft' }).addTo(map);

    map.on('moveend', emitBounds);
    map.on('click', (e) => {
        const candidates = props.draft ? assetsNear(e.containerPoint) : [];
        if (!candidates.length) {
            emit('click', e.latlng.lat, e.latlng.lng);
            return;
        }
        const at = e.latlng;
        chooseLink(at, candidates, (link) => emit('draftAdd', at.lat, at.lng, link));
    });

    // The sidebar and panels change the container size without a window resize.
    resizeObserver = new ResizeObserver(() => map.invalidateSize());
    resizeObserver.observe(el.value!);

    renderAssets();
    renderCables();
    renderChangeMarks();
    emitBounds();
});

onBeforeUnmount(() => {
    resizeObserver?.disconnect();
    map?.remove();
});

watch([() => props.pops, () => props.odcs, () => props.odps, () => props.joints, () => props.selected], renderAssets);
watch([() => props.cables, () => props.selected], renderCables);
watch([() => props.draft, () => props.draftLinks], renderDraft, { deep: true });
watch(() => props.changeMarks, renderChangeMarks);
watch(() => props.pick, renderPick, { deep: true });
watch(() => props.nearest, renderNearest);
watch(() => props.customers, renderCustomers);
watch(() => props.customerFocus, renderCustomerFocus);
// Kept apart: the ODP list reloads on every pan, which must not close an open ticket popup.
watch([() => props.tickets, () => props.incidents], renderTickets);
watch([() => props.odpAlerts, () => props.odps], renderOdpAlerts);
watch([() => props.onuProblems, () => props.badRx], renderOnus);
watch([() => props.onuOld, () => props.badRx], renderOnuOld);
watch([() => props.onuOutages, () => props.odps], renderOnuOutages);
watch(() => props.view, applyView);

defineExpose({
    /** Flies to a ticket or gamas marker (switching the layer on) and opens its popup. */
    openTicket(number: string) {
        const marker = ticketMarkers.get(number);
        if (!marker) return;
        if (!map.hasLayer(ticketLayer)) ticketLayer.addTo(map);
        const z = Math.max(map.getZoom(), 17);
        map.once('moveend', () => marker.openPopup());
        map.flyTo(marker.getLatLng(), z, { duration: 0.6 });
    },
    flyTo(lat: number, lng: number, zoom?: number) {
        const z = Math.max(zoom ?? map.getZoom(), 17);
        let target = L.latLng(lat, lng);
        // On phones the bottom sheet covers the lower half: aim for a point higher up the screen.
        const { x: width, y: height } = map.getSize();
        if (width < 768) target = map.unproject(map.project(target, z).add([0, height * 0.22]), z);
        map.flyTo(target, z, { duration: 0.6 });
    },
    /** Zooms so the whole circle of `radius` meters around the point is visible. */
    showRadius(lat: number, lng: number, radius: number) {
        map.flyToBounds(L.latLng(lat, lng).toBounds(radius * 2.4), { duration: 0.6 });
    },
    showMyLocation(lat: number, lng: number, accuracy: number) {
        myLocation?.remove();
        myLocation = L.circleMarker([lat, lng], { radius: 8, color: '#fff', weight: 3, fillColor: '#2563eb', fillOpacity: 1 })
            .bindTooltip(`Lokasi saya (±${Math.round(accuracy)} m)`)
            .addTo(map);
        map.flyTo([lat, lng], 18, { duration: 0.6 });
    },
});
</script>

<template>
    <div ref="el" class="absolute inset-0 z-0" />
</template>
