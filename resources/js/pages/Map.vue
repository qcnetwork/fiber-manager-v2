<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import AssetForm from '@/components/map/AssetForm.vue';
import CableForm from '@/components/map/CableForm.vue';
import CablePanel from '@/components/map/CablePanel.vue';
import CoreDialog from '@/components/map/CoreDialog.vue';
import CustomerForm from '@/components/map/CustomerForm.vue';
import CustomerPanel from '@/components/map/CustomerPanel.vue';
import DraftBar from '@/components/map/DraftBar.vue';
import DraftPanel from '@/components/map/DraftPanel.vue';
import JointPanel from '@/components/map/JointPanel.vue';
import MapToolButton from '@/components/map/MapToolButton.vue';
import MoveCustomerDialog from '@/components/map/MoveCustomerDialog.vue';
import NearestPanel from '@/components/map/NearestPanel.vue';
import NetworkMap from '@/components/map/NetworkMap.vue';
import { mapViews, type MapLayerPrefs, type MapView } from '@/lib/mapLayers';
import OdcPanel from '@/components/map/OdcPanel.vue';
import OdpPanel from '@/components/map/OdpPanel.vue';
import OltForm from '@/components/map/OltForm.vue';
import OltPortDialog from '@/components/map/OltPortDialog.vue';
import PopForm from '@/components/map/PopForm.vue';
import PopPanel from '@/components/map/PopPanel.vue';
import PortDialog from '@/components/map/PortDialog.vue';
import TicketPanel from '@/components/map/TicketPanel.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { PHOTO_DRAFTS } from '@/composables/useApproval';
import { useLiveTickets } from '@/composables/useLiveTickets';
import AppLayout from '@/layouts/AppLayout.vue';
import { isUrl, parseCoordinates, precisionWarning, resolveLocation } from '@/lib/coordinates';
import { currentPosition, getJson } from '@/lib/http';
import { cableTypes } from '@/lib/leaflet';
import {
    emptyTicketFilter,
    GAMAS_COLOR,
    incidentMatches,
    KIND_COLORS,
    kindLabels as ticketKindLabels,
    ticketFilterActive,
    ticketMatches,
    type TicketFilter,
} from '@/lib/tickets';
import { BAD_RX_COLOR, onuStatusColor, type OnuMapData } from '@/lib/onus';
import type {
    Area,
    AssetKind,
    AssetStatus,
    BreadcrumbItem,
    Cable,
    CableCore,
    CableEndKind,
    CableEndpoint,
    CableLine,
    CableType,
    Customer,
    CustomerMarker,
    DraftItem,
    JointDetail,
    JointMarker,
    LiveTicket,
    LatLng,
    MapItemKind,
    NearestOdp,
    Odc,
    OdcDetail,
    OdcMarker,
    OdcOption,
    Odp,
    OdpMarker,
    OdpPort,
    Olt,
    Pop,
    PopMarker,
    SharedData,
    SpliceBox,
    SpliceBoxType,
    StoredChange,
} from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Activity,
    Box,
    ChevronDown,
    ChevronUp,
    CircleDot,
    Crosshair,
    Diamond,
    Eye,
    EyeOff,
    ListTree,
    LoaderCircle,
    Maximize,
    Minimize,
    Network,
    Radar,
    Search,
    Spline,
    Ticket,
} from '@lucide/vue';
import { useDebounceFn, useDocumentVisibility, useFullscreen, useIntervalFn, useLocalStorage, useMediaQuery } from '@vueuse/core';
import { computed, nextTick, onMounted, provide, ref, watch } from 'vue';

const props = defineProps<{
    areas: Area[];
    can: { edit: boolean; delete: boolean; chooseArea: boolean };
    coverageRadius: number;
    mapLayers: MapLayerPrefs;
    /** Mode for a first visit (by role); after that the mode last used in this browser. */
    defaultView: MapView;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Peta Jaringan', href: '/map' }];

const page = usePage<SharedData>();
const approvalCount = computed(() => (page.props.auth.canApprove ? page.props.approvals?.pending : page.props.approvals?.decided_unseen) ?? 0);

const mapRef = ref<InstanceType<typeof NetworkMap>>();

// ---- Initial view: last position this browser used, else the user's area, else Indonesia.
const VIEW_KEY = 'odp-map-view';
function initialView(): { center: [number, number]; zoom: number } {
    try {
        const saved = JSON.parse(localStorage.getItem(VIEW_KEY) ?? 'null');
        if (saved?.center && saved?.zoom) return saved;
    } catch {
        // ignore unavailable or corrupt storage
    }
    const area = props.areas.find((a) => a.center_lat !== null && a.center_lng !== null);
    return area ? { center: [area.center_lat!, area.center_lng!], zoom: 15 } : { center: [-2.5, 118], zoom: 5 };
}
const view = initialView();

// ---- Markers in view
const pops = ref<PopMarker[]>([]);
const odcs = ref<OdcMarker[]>([]);
const odps = ref<OdpMarker[]>([]);
const joints = ref<JointMarker[]>([]);
const cables = ref<CableLine[]>([]);
const truncated = ref(false);
const filters = ref({ area_id: null as number | null, status: '' });
let lastBbox = '';
let featureRequest = 0;

async function loadFeatures(bbox = lastBbox) {
    if (!bbox) return;
    lastBbox = bbox;
    const requestId = ++featureRequest;
    const data = await getJson<{
        pops: PopMarker[];
        odcs: OdcMarker[];
        odps: OdpMarker[];
        joints: JointMarker[];
        cables: CableLine[];
        truncated: boolean;
    }>(route('map.features'), { bbox, ...filters.value });
    if (requestId !== featureRequest) return; // a newer pan/zoom already answered
    pops.value = data.pops;
    odcs.value = data.odcs;
    odps.value = data.odps;
    joints.value = data.joints ?? [];
    cables.value = data.cables;
    truncated.value = data.truncated;
}
watch(filters, () => loadFeatures(), { deep: true });

// ---- Customers: off unless the user's map settings say otherwise, and only fetched when zoomed in, since there can be thousands.
const CUSTOMER_MIN_ZOOM = 15;
const showCustomers = ref(props.mapLayers.customers);
const customers = ref<CustomerMarker[]>([]);
const customersTruncated = ref(false);
const zoom = ref(view.zoom);
let customerRequest = 0;

async function loadCustomers() {
    const requestId = ++customerRequest;
    if (!showCustomers.value || zoom.value < CUSTOMER_MIN_ZOOM || !lastBbox) {
        customers.value = [];
        return;
    }
    const data = await getJson<{ customers: CustomerMarker[]; truncated: boolean }>(route('map.customers'), {
        bbox: lastBbox,
        area_id: filters.value.area_id,
    });
    if (requestId !== customerRequest) return;
    customers.value = data.customers;
    customersTruncated.value = data.truncated;
}
watch([showCustomers, () => filters.value.area_id], loadCustomers);

// ---- Mode: Infrastruktur (the network, editing) or Monitoring (running tickets over a faded network, view only).
// A link can ask for one (?view=…); a ticket link means monitoring and an approval link the network. Otherwise the
// mode last used in this browser, else the role's default.
const VIEW_MODE_KEY = 'map.view';
const pageParams = new URL(page.url, window.location.origin).searchParams;
const linkedTicket = pageParams.get('ticket');

function initialMapView(): MapView {
    if (pageParams.get('approval') || pageParams.get('batch')) return 'infra';
    const asked = pageParams.get('view');
    if (asked === 'infra' || asked === 'monitoring') return asked;
    if (linkedTicket) return 'monitoring';
    try {
        const saved = localStorage.getItem(VIEW_MODE_KEY);
        if (saved === 'infra' || saved === 'monitoring') return saved;
    } catch {
        // storage unavailable
    }
    return props.defaultView;
}
const mapView = ref<MapView>(initialMapView());
const monitoring = computed(() => mapView.value === 'monitoring');
const viewIcons = { infra: Network, monitoring: Activity };

/** Monitoring is for looking: the panels there offer no edit or delete. */
const allowed = computed(() => (monitoring.value ? { edit: false, delete: false } : props.can));

// ---- Live tickets from Ticketing: polled every minute in monitoring mode while the tab is visible.
// A link from the monitoring page (?ticket=…) opens that ticket once it is drawn.
const {
    data: liveTickets,
    loading: ticketsLoading,
    now: ticketsNow,
    load: loadTickets,
    refreshIfOld: refreshTickets,
} = useLiveTickets(() => monitoring.value);
if (linkedTicket) {
    const stop = watch(liveTickets, async (data) => {
        if (!data) return;
        stop();
        await nextTick();
        mapRef.value?.openTicket(linkedTicket);
    });
}
const openTicketCount = computed(() => liveTickets.value?.tickets.length ?? 0);

// ---- ONU status from the NMS: polled every minute in monitoring mode while the tab is visible.
const mapOnus = ref<OnuMapData | null>(null);
const pageVisibility = useDocumentVisibility();
// "ONU mati lama" is only fetched while its layer is on.
const showOnuOld = ref(props.mapLayers.monitoring.onus_old);
async function loadOnus() {
    if (!monitoring.value) return;
    try {
        mapOnus.value = await getJson<OnuMapData>(route('map.onus'), { area_id: filters.value.area_id, old: showOnuOld.value ? 1 : 0 });
    } catch {
        // Keep what is shown; the next poll tries again.
    }
}
useIntervalFn(() => pageVisibility.value === 'visible' && loadOnus(), 60_000);
watch([monitoring, () => filters.value.area_id, showOnuOld], loadOnus, { immediate: true });
watch(pageVisibility, (v) => v === 'visible' && loadOnus());
// The symbol legend starts folded into a small button so it does not cover the map; the choice is remembered per browser.
const legendOpen = useLocalStorage('fibermap.map.legend_open', false);
const onuLegend = [
    { label: 'LOS', color: onuStatusColor(2) },
    { label: 'Dying Gasp (listrik)', color: onuStatusColor(5) },
    { label: 'Offline', color: onuStatusColor(7) },
    { label: 'Redaman buruk', color: BAD_RX_COLOR },
    { label: 'Online (titik pelanggan)', color: onuStatusColor(4) },
];

// The list's filter also decides what the map shows; it stays while the list is closed (the Tiket button says so).
const ticketFilter = ref<TicketFilter>(emptyTicketFilter());
const filteredTickets = computed(() => (liveTickets.value?.tickets ?? []).filter((t) => ticketMatches(t, ticketFilter.value)));
const filteredIncidents = computed(() => (liveTickets.value?.incidents ?? []).filter((g) => incidentMatches(g, ticketFilter.value)));
const ticketsFiltered = computed(() => ticketFilterActive(ticketFilter.value));

function startTickets() {
    closePanel();
    mode.value = 'tickets';
    if (!liveTickets.value) loadTickets();
}

/** A form or cable drawing is open: finish or cancel it before switching modes. */
const editing = computed(() => ['form', 'cable', 'customer-form', 'pop-form'].includes(mode.value) || !!storedEdit.value);

function setMapView(view: MapView) {
    if (view === mapView.value || editing.value) return;
    // The ticket list and drafts belong to one mode; an open asset panel stays (read-only in monitoring).
    if (mode.value === 'tickets' || mode.value === 'draft' || mode.value === 'nearest') closePanel();
    mapView.value = view;
    try {
        localStorage.setItem(VIEW_MODE_KEY, view);
    } catch {
        // storage unavailable
    }
    const url = new URL(window.location.href);
    url.searchParams.set('view', view);
    url.searchParams.delete('ticket');
    window.history.replaceState(window.history.state, '', url);
    if (view === 'monitoring') {
        refreshTickets();
        // Desktop: the ticket list opens beside the map; phones keep the map clear (the Tiket button opens it).
        if (mode.value === 'idle' && !isPhone.value) startTickets();
    }
}

const mapCenter = ref<[number, number]>(view.center);

function onBounds(bbox: string, center: [number, number], newZoom: number) {
    loadFeatures(bbox);
    zoom.value = newZoom;
    loadCustomers();
    mapCenter.value = center;
    try {
        localStorage.setItem(VIEW_KEY, JSON.stringify({ center, zoom: newZoom }));
    } catch {
        // storage unavailable
    }
}

// ---- Side panel state
type Mode = 'idle' | 'detail' | 'form' | 'nearest' | 'cable' | 'customer-form' | 'pop-form' | 'draft' | 'tickets';
const mode = ref<Mode>('idle');
const selected = ref<{ kind: MapItemKind; id: number } | null>(null);
const popDetail = ref<Pop | null>(null);
const odpDetail = ref<Odp | null>(null);
const odcDetail = ref<OdcDetail | null>(null);
const jointDetail = ref<JointDetail | null>(null);
const cableDetail = ref<Cable | null>(null);
const customerDetail = ref<Customer | null>(null);
const loadingDetail = ref(false);

function clearDetails() {
    popDetail.value = null;
    odpDetail.value = null;
    odcDetail.value = null;
    jointDetail.value = null;
    cableDetail.value = null;
    customerDetail.value = null;
}

async function select(kind: MapItemKind, id: number, fly = false) {
    // Assets that only exist as drafts (negative id) open their draft panel.
    if (id < 0) {
        clearDetails();
        selected.value = { kind, id };
        mode.value = 'draft';
        return;
    }
    // Reloading the same item (after a change) keeps the panel content until the new data arrives.
    const same = selected.value?.kind === kind && selected.value.id === id;
    mode.value = 'detail';
    selected.value = { kind, id };
    loadingDetail.value = true;
    try {
        if (kind === 'pop') {
            const pop = (await getJson<{ pop: Pop }>(route('pops.show', { pop: id }))).pop;
            if (!same) clearDetails();
            popDetail.value = pop;
            if (fly && pop.lat !== null && pop.lng !== null) mapRef.value?.flyTo(pop.lat, pop.lng);
        } else if (kind === 'customer') {
            const customer = (await getJson<{ customer: Customer }>(route('customers.show', { customer: id }))).customer;
            if (!same) clearDetails();
            customerDetail.value = customer;
            const at = customer.lat !== null && customer.lng !== null ? customer : customer.port?.odp;
            if (fly && at) mapRef.value?.flyTo(at.lat!, at.lng!);
        } else if (kind === 'cable') {
            const cable = (await getJson<{ cable: Cable }>(route('cables.show', { cable: id }))).cable;
            if (!same) clearDetails();
            cableDetail.value = cable;
            const middle = cable.path[Math.floor(cable.path.length / 2)];
            if (fly && middle) mapRef.value?.flyTo(middle[0], middle[1]);
        } else if (kind === 'odp') {
            const odp = (await getJson<{ odp: Odp }>(route('odps.show', { odp: id }))).odp;
            if (!same) clearDetails();
            odpDetail.value = odp;
            if (fly) mapRef.value?.flyTo(odp.lat, odp.lng);
        } else if (kind === 'joint') {
            const joint = await getJson<JointDetail>(route('joints.show', { joint: id }));
            if (!same) clearDetails();
            jointDetail.value = joint;
            if (fly) mapRef.value?.flyTo(joint.joint.lat, joint.joint.lng);
        } else {
            const odc = await getJson<OdcDetail>(route('odcs.show', { odc: id }));
            if (!same) clearDetails();
            odcDetail.value = odc;
            if (fly) mapRef.value?.flyTo(odc.odc.lat, odc.odc.lng);
        }
    } finally {
        loadingDetail.value = false;
    }
}

function closePanel() {
    mode.value = 'idle';
    selected.value = null;
    clearDetails();
    pick.value = null;
    nearest.value = null;
    draft.value = null;
}

// ---- Customers: edit (incl. location) and move to another port
const movingCustomer = ref<Customer | null>(null);

/** Selected customer highlighted on the map, also while the customer layer is off. */
const customerFocus = computed(() => {
    const c = customerDetail.value;
    if (!c || c.lat === null || c.lng === null) return null;
    const odp = c.port?.odp;
    return { lat: c.lat, lng: c.lng, odp_latlng: odp ? ([odp.lat, odp.lng] as [number, number]) : null };
});

function startCustomerEdit() {
    const c = customerDetail.value;
    if (!c) return;
    pick.value = c.lat !== null && c.lng !== null ? { lat: c.lat, lng: c.lng } : null;
    formKey.value++;
    mode.value = 'customer-form';
}

function afterCustomerChange() {
    endStoredEdit();
    const c = customerDetail.value;
    pick.value = null;
    loadFeatures(); // port usage of the ODPs changed
    loadCustomers();
    if (c) select('customer', c.id);
}

function onCustomerMoved() {
    movingCustomer.value = null;
    afterCustomerChange();
}

// ---- POP: location, OLTs and their PON ports
const oltFormPopId = ref<number | null>(null);
const editingOlt = ref<Olt | null>(null);
const activeOltPort = ref<{ oltId: number; portId: number } | null>(null);

// Looked up in the latest POP data, so the port dialog shows changes right after saving.
const activeOlt = computed(() => popDetail.value?.olts.find((o) => o.id === activeOltPort.value?.oltId) ?? null);
const activePonPort = computed(() => activeOlt.value?.ports.find((p) => p.id === activeOltPort.value?.portId) ?? null);

function openOltForm(olt: Olt | null) {
    editingOlt.value = olt;
    oltFormPopId.value = popDetail.value?.id ?? null;
}

function afterPopChange() {
    const pop = popDetail.value;
    oltFormPopId.value = null;
    pick.value = null;
    loadFeatures(); // POP port usage and guide lines
    if (pop) select('pop', pop.id);
}

function deleteOlt(olt: Olt) {
    const used = olt.ports.reduce((n, p) => n + p.odcs.length, 0);
    if (!confirm(`Hapus OLT ${olt.code}?${used ? `\n${used} ODC akan kehilangan sambungan ke OLT.` : ''}`)) return;
    router.delete(route('olts.destroy', { olt: olt.id }), { preserveScroll: true, preserveState: true, onSuccess: afterPopChange });
}

function startPopEdit() {
    const pop = popDetail.value;
    if (!pop) return;
    pick.value = pop.lat !== null && pop.lng !== null ? { lat: pop.lat, lng: pop.lng } : { lat: mapCenter.value[0], lng: mapCenter.value[1] };
    formKey.value++;
    mode.value = 'pop-form';
}

function selectOdcFromPop(id: number) {
    activeOltPort.value = null;
    select('odc', id, true);
}

// ---- Create / edit
const formKind = ref<AssetKind>('odp');
const formAsset = ref<Odc | Odp | SpliceBox | null>(null);
const formDefaultOdcId = ref<number | null>(null);
const pick = ref<{ lat: number; lng: number } | null>(null);
const formKey = ref(0);

function startCreate(kind: AssetKind, odcId: number | null = null, near?: { lat: number; lng: number }) {
    closePanel();
    formKind.value = kind;
    formAsset.value = null;
    formDefaultOdcId.value = odcId;
    pick.value = near ? { lat: near.lat + 0.0005, lng: near.lng + 0.0005 } : { lat: mapCenter.value[0], lng: mapCenter.value[1] };
    formKey.value++;
    mode.value = 'form';
}

function startEdit() {
    const asset = odpDetail.value ?? odcDetail.value?.odc ?? jointDetail.value?.joint;
    if (!asset) return;
    formKind.value = odpDetail.value ? 'odp' : odcDetail.value ? 'odc' : 'joint';
    formAsset.value = asset;
    formDefaultOdcId.value = null;
    pick.value = { lat: asset.lat, lng: asset.lng };
    formKey.value++;
    mode.value = 'form';
}

function onFormSaved() {
    endStoredEdit();
    const editing = formAsset.value ? { kind: formKind.value, id: formAsset.value.id } : null;
    pick.value = null;
    loadFeatures();
    if (editing) select(editing.kind, editing.id);
    else closePanel();
}

function onFormCancel() {
    endStoredEdit();
    const editing = formAsset.value ? { kind: formKind.value, id: formAsset.value.id } : null;
    pick.value = null;
    if (editing) select(editing.kind, editing.id);
    else closePanel();
}

function locate(lat: number, lng: number) {
    pick.value = { lat, lng };
    mapRef.value?.flyTo(lat, lng);
}

function destroy() {
    // Customers are released from their port in the port dialog, and POPs are areas (admin page); neither is deleted here.
    if (!selected.value || selected.value.kind === 'customer' || selected.value.kind === 'pop') return;
    const { kind, id } = selected.value;
    const label = {
        odp: `ODP ${odpDetail.value?.code}?\nSemua data port ODP ini ikut terhapus.`,
        odc: `ODC ${odcDetail.value?.odc.code}?\nODP yang terhubung akan kehilangan ODC induknya.`,
        joint: `${jointDetail.value?.joint.code}?\nKabel yang tersambung akan dilepas dari titik ini.`,
        cable: `kabel ${cableDetail.value?.code ?? ''}?`,
    }[kind];
    if (!confirm(`Hapus ${label}`)) return;

    router.delete(route(`${kind}s.destroy`, { [kind]: id }), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            closePanel();
            loadFeatures();
        },
    });
}

function refreshSelected() {
    if (selected.value) select(selected.value.kind, selected.value.id);
}

// ---- Ports
const activePort = ref<OdpPort | null>(null);
const activeCore = ref<CableCore | null>(null);
function onPortSaved() {
    endStoredEdit();
    activePort.value = null;
    if (selected.value) select(selected.value.kind, selected.value.id);
    loadFeatures();
    loadCustomers(); // the customer may have got a location
}

// ---- Nearest ODP
const nearestPoint = ref<{ lat: number; lng: number } | null>(null);
const nearestResults = ref<NearestOdp[] | null>(null);
const nearestRadius = ref(props.coverageRadius);
const nearestLoading = ref(false);
const nearestError = ref('');
const nearest = ref<{ lat: number; lng: number; radius: number; results: NearestOdp[] } | null>(null);
// Set when the point came from a Google Maps link, which may be off.
const nearestWarning = ref<string | null>(null);

function startNearest() {
    closePanel();
    nearestPoint.value = null;
    nearestResults.value = null;
    nearestError.value = '';
    nearestWarning.value = null;
    mode.value = 'nearest';
}

function nearestAt(lat: number, lng: number, warning: string | null = null) {
    nearestWarning.value = warning;
    nearestPoint.value = { lat, lng };
    return searchNearest();
}

async function nearestFromText(text: string) {
    nearestLoading.value = true;
    nearestError.value = '';
    try {
        const loc = await resolveLocation(text);
        if (!loc) throw new Error('Isi dengan koordinat (mis. -7.0429, 109.5813) atau link Google Maps.');
        mapRef.value?.flyTo(loc.lat, loc.lng);
        await nearestAt(loc.lat, loc.lng, precisionWarning(loc.precision));
    } catch (e) {
        nearestError.value = (e as Error).message;
        nearestLoading.value = false;
    }
}

async function searchNearest() {
    if (!nearestPoint.value) return;
    nearestLoading.value = true;
    nearestError.value = '';
    try {
        const data = await getJson<{ odps: NearestOdp[] }>(route('map.nearest'), { ...nearestPoint.value, radius: nearestRadius.value });
        nearestResults.value = data.odps;
        nearest.value = { ...nearestPoint.value, radius: nearestRadius.value, results: data.odps };
    } catch (e) {
        nearestError.value = (e as Error).message;
    } finally {
        nearestLoading.value = false;
    }
}
watch(nearestRadius, searchNearest);

async function nearestFromGps() {
    nearestLoading.value = true;
    try {
        const pos = await currentPosition();
        mapRef.value?.flyTo(pos.lat, pos.lng);
        await nearestAt(pos.lat, pos.lng);
    } catch (e) {
        nearestError.value = (e as Error).message;
        nearestLoading.value = false;
    }
}

// ---- Cable drawing: the page owns the path so map clicks and the form share it
const draft = ref<LatLng[] | null>(null);
/** Per path vertex: the POP/ODC/ODP it is attached to. The first and last are the cable ends, the rest are pass-through points. */
const draftLinks = ref<(CableEndpoint | null)[]>([]);
const draftFrom = computed(() => draftLinks.value[0] ?? null);
const draftTo = computed(() => (draftLinks.value.length > 1 ? (draftLinks.value[draftLinks.value.length - 1] ?? null) : null));
const draftStops = computed(() =>
    draftLinks.value.flatMap((link, vertex) => (link && vertex > 0 && vertex < draftLinks.value.length - 1 ? [{ vertex, ...link }] : [])),
);
const editingCable = ref<Cable | null>(null);

function startCable(cable: Cable | null = null) {
    closePanel();
    editingCable.value = cable;
    draft.value = cable ? cable.path.map(([lat, lng]) => [lat, lng] as LatLng) : [];
    draftLinks.value = draft.value.map(() => null);
    for (const point of cable?.route ?? []) {
        if (point.kind && point.asset) draftLinks.value[point.vertex] = { type: point.kind, id: point.asset.id, code: point.asset.code };
    }
    formKey.value++;
    mode.value = 'cable';
}

function addCablePoint(lat: number, lng: number) {
    draft.value!.push([lat, lng]);
    draftLinks.value.push(null);
}

/**
 * The location and label of a POP/ODC/ODP a cable point attaches to (a POP is shown by its name; its code is the area code).
 */
function linkTarget(kind: CableEndKind, id: number): { lat: number; lng: number; link: CableEndpoint } | null {
    if (kind === 'customer') {
        const c = customers.value.find((o) => o.id === id);
        const code = c && (c.customer_code ? `${c.name} (${c.customer_code})` : c.name);
        return c && code ? { lat: c.lat, lng: c.lng, link: { type: kind, id, code } } : null;
    }
    const pop = kind === 'pop' ? pops.value.find((o) => o.id === id) : undefined;
    const markers: { id: number; lat: number; lng: number; code: string }[] =
        kind === 'odc' ? mapOdcs.value : kind === 'joint' ? mapJoints.value : mapOdps.value;
    const asset = pop ?? markers.find((o) => o.id === id);
    return asset ? { lat: asset.lat, lng: asset.lng, link: { type: kind, id, code: pop ? pop.name : asset.code } } : null;
}

/**
 * Attaching a POP/ODC/ODP while drawing adds a vertex on it: the start, the end,
 * or—once the line goes on past it—a point the cable passes through.
 */
function attachCablePoint(kind: CableEndKind, id: number) {
    const target = linkTarget(kind, id);
    if (!target || !draft.value) return;

    // Attaching the asset the line already ends at again does nothing.
    const lastLink = draftLinks.value[draftLinks.value.length - 1];
    if (lastLink && lastLink.type === kind && lastLink.id === id) return;

    draft.value.push([target.lat, target.lng]);
    draftLinks.value.push(target.link);
}

/**
 * A click near an asset while drawing, after the user chose to attach it or keep a plain point.
 */
function onDraftAdd(lat: number, lng: number, link: { kind: CableEndKind; id: number } | null) {
    if (link) attachCablePoint(link.kind, link.id);
    else addCablePoint(lat, lng);
}

function moveCablePoint(index: number, lat: number, lng: number, link: { kind: CableEndKind; id: number } | null) {
    const target = link ? linkTarget(link.kind, link.id) : null;
    // Dropped onto an asset the user chose to attach: snap onto it; anywhere else the point is plain.
    draft.value![index] = target ? [target.lat, target.lng] : [lat, lng];
    draftLinks.value[index] = target?.link ?? null;
}

/**
 * A point added in the middle of the cable; attached and pass-through points after it keep their links since those travel with the vertex list.
 */
function insertCablePoint(index: number, lat: number, lng: number, link: { kind: CableEndKind; id: number } | null) {
    const target = link ? linkTarget(link.kind, link.id) : null;
    draft.value!.splice(index, 0, target ? [target.lat, target.lng] : [lat, lng]);
    draftLinks.value.splice(index, 0, target?.link ?? null);
}

function removeCablePoint(index: number) {
    draft.value!.splice(index, 1);
    draftLinks.value.splice(index, 1);
}

function undoCablePoint() {
    removeCablePoint(draft.value!.length - 1);
}

function clearCable() {
    draft.value = [];
    draftLinks.value = [];
}

function onCableSaved() {
    endStoredEdit();
    const editing = editingCable.value;
    draft.value = null;
    loadFeatures();
    if (editing) select('cable', editing.id);
    else closePanel();
}

function onCableCancel() {
    endStoredEdit();
    const editing = editingCable.value;
    draft.value = null;
    if (editing) select('cable', editing.id);
    else closePanel();
}

// ---- Drafts: a technician's changes not applied yet, shown on the map until approved.
// An approver looking at a batch (from the approval page) sees its changes the same way.
const draftItems = ref<DraftItem[]>([]);
/** The batch an approver is looking at; null shows the technician's own drafts. */
const overlayBatch = ref<number | null>(null);
const ownDrafts = computed(() => page.props.auth.needsApproval && overlayBatch.value === null);
// Photo galleries mark the photos these changes edit or delete.
provide(
    PHOTO_DRAFTS,
    computed(() => new Map(draftItems.value.filter((d) => d.kind === 'photo' && d.subject_id !== null).map((d) => [d.subject_id!, d.action]))),
);

async function loadDrafts() {
    if (overlayBatch.value !== null) {
        draftItems.value = (await getJson<{ items: DraftItem[] }>(route('approvals.overlay', { batch: overlayBatch.value }))).items;
    } else if (page.props.auth.needsApproval) {
        draftItems.value = (await getJson<{ items: DraftItem[] }>(route('drafts.index'))).items;
    }
}
// Every save, delete or submit answers with a new flash object: the drafts may have changed.
watch(
    () => page.props.flash,
    () => loadDrafts(),
);

const num = (value: unknown, fallback = 0) => (value !== null && value !== '' && Number.isFinite(Number(value)) ? Number(value) : fallback);
const text = (value: unknown) => (value === null || value === undefined ? '' : String(value));
const placed = (d: DraftItem) => d.lat !== null && d.lng !== null;
const createdDrafts = (kind: string) => draftItems.value.filter((d) => d.action === 'created' && d.kind === kind);

/** Map markers including assets that only exist as drafts (their id is the draft's token). */
const mapOdcs = computed<OdcMarker[]>(() => [
    ...odcs.value,
    ...createdDrafts('odc')
        .filter(placed)
        .map((d) => ({
            id: d.token,
            code: text(d.payload.code) || (d.label ?? 'ODC'),
            name: text(d.payload.name) || null,
            lat: d.lat!,
            lng: d.lng!,
            status: (d.payload.status ?? 'aktif') as AssetStatus,
            capacity: num(d.payload.capacity),
            odps_count: 0,
            pop_latlng: null,
            draft: true,
        })),
]);
const mapOdps = computed<OdpMarker[]>(() => [
    ...odps.value,
    ...createdDrafts('odp')
        .filter(placed)
        .map((d) => {
            const odcId = d.payload.odc_id ? num(d.payload.odc_id) : null;
            const parent = mapOdcs.value.find((o) => o.id === odcId);
            const capacity = num(d.payload.capacity);
            return {
                id: d.token,
                odc_id: odcId,
                code: text(d.payload.code) || (d.label ?? 'ODP'),
                name: text(d.payload.name) || null,
                lat: d.lat!,
                lng: d.lng!,
                status: (d.payload.status ?? 'aktif') as AssetStatus,
                capacity,
                used_ports: 0,
                free_ports: capacity,
                odc_latlng: parent ? ([parent.lat, parent.lng] as [number, number]) : null,
                draft: true,
            };
        }),
]);
const mapJoints = computed<JointMarker[]>(() => [
    ...joints.value,
    ...createdDrafts('joint')
        .filter(placed)
        .map((d) => ({
            id: d.token,
            type: (d.payload.type ?? 'joint_box') as SpliceBoxType,
            code: d.label ?? (text(d.payload.code) || 'Joint'),
            name: text(d.payload.name) || null,
            lat: d.lat!,
            lng: d.lng!,
            status: (d.payload.status ?? 'aktif') as AssetStatus,
            draft: true,
        })),
]);
const mapCables = computed<CableLine[]>(() => [
    ...cables.value,
    ...createdDrafts('cable')
        .filter((d) => (d.path?.length ?? 0) > 1)
        .map((d) => ({
            id: d.token,
            code: text(d.payload.code) || null,
            type: (d.payload.type ?? 'distribusi') as CableType,
            cores: num(d.payload.cores, 12),
            status: (d.payload.status ?? 'aktif') as AssetStatus,
            path: d.path!.map(([lat, lng]) => [Number(lat), Number(lng)] as LatLng),
            length_m: 0,
            draft: true,
        })),
]);
/** Existing assets a draft changes or removes. */
const changeMarks = computed(() =>
    draftItems.value
        .filter((d) => d.action !== 'created' && ['odc', 'odp', 'joint', 'cable', 'customer'].includes(d.kind) && (placed(d) || d.path?.length))
        .map((d) => ({ lat: d.lat, lng: d.lng, path: d.path, action: d.action, label: d.label ?? '' })),
);
/** Draft ODCs offered as parent in the ODP form, with the ports their draft ODPs already take. */
const draftOdcOptions = computed<OdcOption[]>(() =>
    draftOdcs().map((odc) => ({
        id: odc.id,
        area_id: num(draftItems.value.find((d) => d.token === odc.id)?.payload.area_id),
        area: null,
        code: `${odc.code} (draft)`,
        name: odc.name,
        capacity: odc.capacity,
        used_ports: createdDrafts('odp')
            .filter((d) => num(d.payload.odc_id) === odc.id && d.payload.odc_port)
            .map((d) => num(d.payload.odc_port)),
        distance: null,
    })),
);
function draftOdcs() {
    return mapOdcs.value.filter((o) => o.draft);
}

const selectedDraft = computed(() =>
    mode.value === 'draft' && selected.value ? (draftItems.value.find((d) => d.token === selected.value!.id) ?? null) : null,
);
const draftPhotos = computed(() =>
    selectedDraft.value ? draftItems.value.filter((d) => d.kind === 'photo' && num(d.payload.photoable_id) === selectedDraft.value!.token) : [],
);

/** Opens a draft from the draft list: where it is, with its panel. */
function focusDraft(item: DraftItem) {
    closePanel();
    selected.value = { kind: (['odc', 'odp', 'joint', 'cable', 'customer'].includes(item.kind) ? item.kind : 'odp') as MapItemKind, id: item.token };
    mode.value = 'draft';
    if (placed(item)) mapRef.value?.flyTo(item.lat!, item.lng!);
    else if (item.path?.length) {
        const middle = item.path[Math.floor(item.path.length / 2)];
        mapRef.value?.flyTo(Number(middle[0]), Number(middle[1]));
    }
}

function discardDraft(item: DraftItem) {
    if (!confirm(`Hapus draft ${item.label ?? ''}?`)) return;
    router.delete(route('drafts.destroy', { changeRequest: item.id }), { preserveScroll: true, preserveState: true, onSuccess: closePanel });
}

// ---- Changing a stored change in its map form: the technician's own draft, or an approver's edit of a batch item
const storedEdit = ref<{ change: StoredChange; draftId: number | null; changeRequestId: number | null; user: string | null } | null>(null);
const approvalError = ref('');

function endStoredEdit() {
    if (!storedEdit.value) return;
    storedEdit.value = null;
    const url = new URL(window.location.href);
    url.searchParams.delete('approval');
    window.history.replaceState(window.history.state, '', url);
}

function endpointCode(type: CableEndKind, id: number): string {
    if (type === 'customer') {
        const c = customers.value.find((m) => m.id === id);
        return c ? (c.customer_code ? `${c.name} (${c.customer_code})` : c.name) : `Pelanggan #${id}`;
    }
    const markers: { id: number; code: string | null }[] =
        { pop: pops.value, odc: mapOdcs.value, odp: mapOdps.value, joint: mapJoints.value }[type] ?? [];
    return markers.find((m) => m.id === id)?.code ?? `#${id}`;
}

function payloadPoint(payload: Record<string, unknown>): { lat: number; lng: number } | null {
    const lat = Number(payload.lat);
    const lng = Number(payload.lng);
    return payload.lat !== null && payload.lat !== '' && Number.isFinite(lat) && Number.isFinite(lng) ? { lat, lng } : null;
}

async function openStoredChange(change: StoredChange, how: { draftId?: number; changeRequestId?: number; user?: string | null }) {
    // Set first: the forms read the change's values when they open.
    storedEdit.value = { change, draftId: how.draftId ?? null, changeRequestId: how.changeRequestId ?? null, user: how.user ?? null };
    const [resource, action] = change.route_name.split('.');
    const { payload, route_params: params } = change;
    const point = payloadPoint(payload);

    if (resource === 'odcs' || resource === 'odps' || resource === 'joints') {
        const kind = resource.slice(0, -1) as AssetKind;
        if (action === 'store') startCreate(kind);
        else {
            await select(kind, Number(params[kind]));
            startEdit();
        }
        if (point) {
            pick.value = point;
            mapRef.value?.flyTo(point.lat, point.lng);
        }
    } else if (resource === 'cables') {
        if (action === 'update') await select('cable', Number(params.cable));
        startCable(action === 'update' ? cableDetail.value : null);
        const path = ((payload.path as [number, number][] | undefined) ?? []).map(([lat, lng]) => [Number(lat), Number(lng)] as LatLng);
        const links: (CableEndpoint | null)[] = path.map(() => null);
        const link = (type: unknown, linkId: unknown): CableEndpoint | null =>
            type && linkId ? { type: type as CableEndKind, id: Number(linkId), code: endpointCode(type as CableEndKind, Number(linkId)) } : null;
        if (path.length) links[0] = link(payload.from_type, payload.from_id);
        if (path.length > 1) links[path.length - 1] = link(payload.to_type, payload.to_id);
        for (const stop of (payload.stops as { vertex: number; type: string; id: number }[] | undefined) ?? []) {
            if (stop.vertex > 0 && stop.vertex < path.length - 1) links[stop.vertex] = link(stop.type, stop.id);
        }
        draft.value = path;
        draftLinks.value = links;
        const middle = path[Math.floor(path.length / 2)];
        if (middle) mapRef.value?.flyTo(middle[0], middle[1]);
    } else if (resource === 'customers') {
        await select('customer', Number(params.customer), true);
        startCustomerEdit();
        pick.value = point;
    } else if (resource === 'ports' && change.context?.odp_id) {
        await select('odp', change.context.odp_id, true);
        activePort.value = odpDetail.value?.ports?.find((p) => p.id === Number(params.port)) ?? null;
    }
}

function editDraft(item: DraftItem) {
    openStoredChange({ id: item.id, route_name: item.route_name, route_params: routeParamsOf(item), payload: item.payload }, { draftId: item.id });
}

/** The route parameters of a draft that edits an existing record. */
function routeParamsOf(item: DraftItem): Record<string, number> {
    const resource = item.route_name.split('.')[0];
    const param = { odcs: 'odc', odps: 'odp', joints: 'joint', cables: 'cable', customers: 'customer' }[resource];
    return param && item.subject_id ? { [param]: item.subject_id } : {};
}

async function openApproval(id: number) {
    try {
        const data = await getJson<{ request: StoredChange & { batch_id: number; user: string | null }; overlay: DraftItem[] }>(
            route('approvals.show', { changeRequest: id }),
        );
        overlayBatch.value = data.request.batch_id;
        draftItems.value = data.overlay;
        await openStoredChange(data.request, { changeRequestId: id, user: data.request.user });
    } catch (e) {
        approvalError.value = (e as Error).message;
    }
}

function closePort() {
    activePort.value = null;
    endStoredEdit();
}

onMounted(async () => {
    const params = new URLSearchParams(window.location.search);
    const item = params.get('select')?.match(/^(odc|odp|joint|cable|customer|pop):(\d+)$/);
    if (item) select(item[1] as MapItemKind, Number(item[2]), true);
    // Monitoring on a desktop opens with the ticket list beside the map.
    else if (monitoring.value && !isPhone.value) startTickets();
    const at = params.get('at')?.split(',').map(Number);
    if (at?.length === 2 && at.every(Number.isFinite)) mapRef.value?.flyTo(at[0], at[1], 18);

    const approval = Number(params.get('approval'));
    const batch = Number(params.get('batch'));
    if (approval) return openApproval(approval);
    if (batch) overlayBatch.value = batch;
    await loadDrafts();
    // A batch opened from the approval page: go to its first change.
    const first = batch ? draftItems.value.find((d) => placed(d) || d.path?.length) : null;
    if (first) focusDraft(first);
});

function onMapSelect(kind: MapItemKind, id: number) {
    if (mode.value === 'cable') {
        if (kind !== 'cable') attachCablePoint(kind, id);
    } else if (mode.value !== 'customer-form') {
        select(kind, id);
    }
}

// ---- Map clicks depend on what the panel is doing
function onMapClick(lat: number, lng: number) {
    if (mode.value === 'cable') {
        addCablePoint(lat, lng);
    } else if (mode.value === 'form' || mode.value === 'customer-form' || mode.value === 'pop-form') {
        pick.value = { lat, lng };
    } else if (mode.value === 'nearest') {
        nearestAt(lat, lng);
    } else if (mode.value === 'detail') {
        closePanel();
    }
}

// ---- Toolbar: search & my location
const query = ref('');
const searchResults = ref<
    { kind: MapItemKind; id: number; code: string; name: string | null; detail: string | null; lat: number | null; lng: number | null }[]
>([]);
const kindLabels = { pop: 'POP', odc: 'ODC', odp: 'ODP', joint: 'JB', customer: 'PLG', cable: 'KBL' };
// Pasted coordinates or a Google Maps link are a location, not a code to look up.
const queryIsLocation = computed(() => !!parseCoordinates(query.value) || isUrl(query.value));
const runSearch = useDebounceFn(async () => {
    const q = query.value.trim();
    searchResults.value = q.length < 2 || queryIsLocation.value ? [] : await getJson(route('map.search'), { q });
}, 300);
watch(query, runSearch);

function nearestFromQuery() {
    const text = query.value;
    query.value = '';
    startNearest();
    nearestFromText(text);
}

/** Monitoring: running tickets matching the search (number, customer name or ID), from the list already loaded. */
const ticketResults = computed(() => {
    const q = query.value.trim().toLowerCase();
    if (!monitoring.value || q.length < 2 || queryIsLocation.value) return [];
    return (liveTickets.value?.tickets ?? [])
        .filter((t) => [t.number, t.customer_name, t.customer_code].some((v) => v?.toLowerCase().includes(q)))
        .slice(0, 6);
});

/** On the map when it has a location (clearing a list filter that hides it); otherwise found in the ticket list. */
async function pickTicketResult(ticket: LiveTicket) {
    query.value = '';
    searchResults.value = [];
    if (ticket.lat === null || ticket.lng === null) {
        if (mode.value !== 'tickets') startTickets();
        ticketFilter.value = { ...emptyTicketFilter(), q: ticket.number };
        return;
    }
    if (!filteredTickets.value.includes(ticket)) ticketFilter.value = emptyTicketFilter();
    if (mode.value !== 'tickets') closePanel();
    await nextTick();
    mapRef.value?.openTicket(ticket.number);
}

function pickSearchResult(r: { kind: MapItemKind; id: number }) {
    query.value = '';
    searchResults.value = [];
    select(r.kind, r.id, true);
}

const locatingMe = ref(false);
async function showMyLocation() {
    locatingMe.value = true;
    try {
        const pos = await currentPosition();
        mapRef.value?.showMyLocation(pos.lat, pos.lng, pos.accuracy);
    } catch (e) {
        alert((e as Error).message);
    } finally {
        locatingMe.value = false;
    }
}

const defaultAreaId = computed(() => filters.value.area_id ?? props.areas[0]?.id ?? null);
const panelOpen = computed(() => mode.value !== 'idle');

// Phone bottom sheet: starts at half height so the map stays visible; collapses again when the panel content changes.
const sheetExpanded = ref(false);

// ---- Clear map: hide the toolbar, and/or use the browser's full screen (hides its address bar on phones)
const toolbarHidden = ref(false);
// On phones the open bottom sheet covers the toolbar; elsewhere it stays on the map (at the bottom when the map is narrow).
const isPhone = useMediaQuery('(max-width: 767px)');
const toolbarOnMap = computed(() => !toolbarHidden.value && !(panelOpen.value && isPhone.value));
watch(toolbarHidden, (hidden) => {
    if (hidden) {
        query.value = '';
        searchResults.value = [];
    }
});

// The whole page goes full screen, not just the map, so dialogs and panels still show.
const {
    isSupported: canFullscreen,
    isFullscreen,
    toggle: toggleFullscreen,
} = useFullscreen(typeof document !== 'undefined' ? document.documentElement : undefined);
watch([mode, selected], () => (sheetExpanded.value = false));
</script>

<template>
    <Head title="Peta Jaringan" />

    <AppLayout :breadcrumbs="breadcrumbs" map-page>
        <div class="relative min-h-[480px] flex-1">
            <!-- Fixed to the content area so only the panel scrolls, not the page. -->
            <div class="absolute inset-0 flex overflow-hidden md:rounded-b-xl">
                <!-- Map: the overlays below lay out by its width (container queries), not the window's, so a split screen
                     or an open panel gets the compact phone toolbar instead of buttons piling up. -->
                <div class="@container/map relative min-w-0 flex-1">
                    <NetworkMap
                        ref="mapRef"
                        :odcs="monitoring ? odcs : mapOdcs"
                        :odps="monitoring ? odps : mapOdps"
                        :joints="monitoring ? joints : mapJoints"
                        :cables="monitoring ? cables : mapCables"
                        :change-marks="monitoring ? [] : changeMarks"
                        :draft="mode === 'cable' ? draft : null"
                        :draft-links="draftLinks.map(Boolean)"
                        :selected="selected"
                        :pick="mode === 'form' || mode === 'customer-form' || mode === 'pop-form' ? pick : null"
                        :nearest="mode === 'nearest' ? nearest : null"
                        :pops="pops"
                        :customers="customers"
                        :customer-focus="mode === 'detail' ? customerFocus : null"
                        :center="view.center"
                        :zoom="view.zoom"
                        :layers="mapLayers"
                        :view="mapView"
                        :tickets="filteredTickets"
                        :incidents="filteredIncidents"
                        :odp-alerts="liveTickets?.odp_alerts ?? []"
                        :onu-problems="mapOnus?.problems ?? []"
                        :onu-old="mapOnus?.old ?? []"
                        @onu-old-toggle="(on: boolean) => (showOnuOld = on)"
                        :onu-outages="mapOnus?.odp_outages ?? []"
                        :bad-rx="mapOnus?.bad_rx"
                        @bounds="onBounds"
                        @customers-toggle="(on) => (showCustomers = on)"
                        @select="onMapSelect"
                        @click="onMapClick"
                        @pick-move="(lat, lng) => (pick = { lat, lng })"
                        @draft-move="moveCablePoint"
                        @draft-add="onDraftAdd"
                        @draft-insert="insertCablePoint"
                        @draft-remove="removeCablePoint"
                    />

                    <!-- Phones: no page header, so the menu floats over the map (the zoom buttons are hidden there; pinch instead). -->
                    <SidebarTrigger v-if="!toolbarHidden" class="absolute top-2 left-2 z-10 size-11 rounded-full map-glass md:hidden" />
                    <!-- Something waits on the approval page: a dot on the phone menu button. -->
                    <span
                        v-if="!toolbarHidden && approvalCount"
                        class="pointer-events-none absolute top-2 left-10 z-10 size-3 rounded-full bg-red-600 ring-2 ring-background md:hidden"
                    />

                    <!-- Approver looking at a batch, or changing one of its items before approving it. -->
                    <div
                        v-if="!monitoring && (overlayBatch !== null || approvalError)"
                        class="absolute top-14 left-1/2 z-20 flex w-[calc(100%-1rem)] max-w-lg -translate-x-1/2 items-center gap-2 rounded-2xl bg-amber-50/85 px-4 py-2.5 text-sm text-amber-900 shadow-[0_0_0_0.5px_rgb(180_83_9/0.25),0_4px_16px_rgb(0_0_0/0.12)] backdrop-blur-xl md:top-14 dark:bg-amber-950/80 dark:text-amber-100"
                        :class="panelOpen && 'max-md:hidden'"
                    >
                        <span v-if="approvalError" class="flex-1">Request tidak bisa dibuka: {{ approvalError }}</span>
                        <span v-else-if="storedEdit?.changeRequestId" class="flex-1">
                            Mengubah isi request #{{ storedEdit.changeRequestId }} dari {{ storedEdit.user ?? 'teknisi' }}. Simpan, lalu setujui
                            paketnya.
                        </span>
                        <span v-else class="flex-1"
                            >Paket #{{ overlayBatch }}: {{ draftItems.length }} perubahan (garis putus-putus / tanda oranye).</span
                        >
                        <Link :href="route('approvals.index')" class="shrink-0 font-medium underline">Ke Approval</Link>
                    </div>

                    <!-- Technician: drafts not sent yet. Top on phones (the toolbar is at the bottom), bottom centre on desktop. -->
                    <div
                        v-if="!monitoring && ownDrafts && draftItems.length && mode !== 'cable'"
                        class="pointer-events-none absolute top-14 left-1/2 z-20 w-[calc(100%-1rem)] max-w-sm -translate-x-1/2 @2xl/map:top-auto @2xl/map:bottom-8"
                        :class="panelOpen && 'max-md:hidden'"
                    >
                        <DraftBar :items="draftItems" @focus="focusDraft" />
                    </div>

                    <!-- Toolbar hidden for a clear map: one button brings it back (bottom right on phones, top left on desktop). -->
                    <Button
                        v-if="toolbarHidden"
                        variant="ghost"
                        class="absolute right-3 bottom-[calc(env(safe-area-inset-bottom)+1.75rem)] z-10 h-11 rounded-full map-glass px-4 @2xl/map:top-2 @2xl/map:right-auto @2xl/map:bottom-auto @2xl/map:left-14 @2xl/map:h-10"
                        :class="panelOpen && 'max-md:hidden'"
                        title="Tampilkan pencarian dan menu"
                        @click="toolbarHidden = false"
                    >
                        <ChevronUp class="size-4 @2xl/map:hidden" />
                        <Eye class="size-4 @max-2xl/map:hidden" />
                        Menu
                    </Button>

                    <!-- Toolbar: docked at the bottom on phones (within thumb reach), along the top on desktop -->
                    <div
                        v-show="!toolbarHidden"
                        class="pointer-events-none absolute inset-x-2 bottom-[calc(env(safe-area-inset-bottom)+1.5rem)] z-10 flex flex-col-reverse gap-2 @2xl/map:inset-x-auto @2xl/map:top-2 @2xl/map:right-14 @2xl/map:bottom-auto @2xl/map:left-14 @2xl/map:flex-row @2xl/map:flex-wrap @2xl/map:items-start"
                        :class="panelOpen && 'max-md:hidden'"
                    >
                        <div class="pointer-events-auto relative flex w-full gap-2 @2xl/map:max-w-80">
                            <div class="relative min-w-0 flex-1">
                                <Search class="absolute top-3.5 left-3 size-4 text-muted-foreground @2xl/map:top-3 @2xl/map:left-2.5" />
                                <Input
                                    v-model="query"
                                    type="search"
                                    enterkeyhint="search"
                                    :placeholder="
                                        monitoring ? 'Nomor tiket, pelanggan, kode ODP…' : 'Kode, nama, alamat, catatan, koordinat, link Maps…'
                                    "
                                    class="h-11 rounded-full border-0 map-glass pl-9 text-base @2xl/map:h-10 @2xl/map:pl-8 @2xl/map:text-sm"
                                    @keydown.enter="queryIsLocation && nearestFromQuery()"
                                />
                            </div>
                            <Button
                                variant="ghost"
                                size="icon"
                                class="size-11 shrink-0 rounded-full map-glass @2xl/map:size-10"
                                title="Sembunyikan menu (peta penuh)"
                                @click="toolbarHidden = true"
                            >
                                <ChevronDown class="size-5 @2xl/map:hidden" />
                                <EyeOff class="size-4 @max-2xl/map:hidden" />
                            </Button>
                            <!-- Results open upwards on phones, so they stay above the keyboard and the thumb. -->
                            <div
                                v-if="queryIsLocation"
                                class="absolute bottom-full mb-2 w-full overflow-hidden rounded-2xl map-glass text-sm @2xl/map:top-full @2xl/map:bottom-auto @2xl/map:mt-2 @2xl/map:mb-0"
                            >
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-2 px-4 py-2.5 text-left hover:bg-foreground/5"
                                    @click="nearestFromQuery"
                                >
                                    <Radar class="size-4 shrink-0" /> Cari ODP terdekat dari lokasi ini
                                </button>
                            </div>
                            <ul
                                v-if="searchResults.length || ticketResults.length"
                                class="absolute bottom-full mb-2 max-h-[50svh] w-full overflow-y-auto rounded-2xl map-glass p-1 text-sm @2xl/map:top-full @2xl/map:bottom-auto @2xl/map:mt-2 @2xl/map:mb-0"
                            >
                                <li v-for="t in ticketResults" :key="'t' + t.number">
                                    <button
                                        type="button"
                                        class="flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left hover:bg-foreground/5 @2xl/map:py-2"
                                        @click="pickTicketResult(t)"
                                    >
                                        <span
                                            class="rounded px-1.5 text-[10px] font-bold text-white uppercase"
                                            :style="{ background: KIND_COLORS[t.kind] }"
                                            >{{ ticketKindLabels[t.kind] }}</span
                                        >
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate">{{ t.number }}</span>
                                            <span class="block truncate text-xs text-muted-foreground"
                                                >{{ t.customer_name ?? 'Tanpa nama' }} · {{ t.status_label
                                                }}{{ t.lat === null ? ' · tanpa lokasi' : '' }}</span
                                            >
                                        </span>
                                    </button>
                                </li>
                                <li v-for="r in searchResults" :key="r.kind + r.id">
                                    <button
                                        type="button"
                                        class="flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left hover:bg-foreground/5 @2xl/map:py-2"
                                        @click="pickSearchResult(r)"
                                    >
                                        <span
                                            class="rounded px-1.5 text-[10px] font-bold uppercase"
                                            :class="r.kind === 'customer' ? 'bg-teal-600 text-white' : 'bg-muted'"
                                            >{{ kindLabels[r.kind] }}</span
                                        >
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate">{{ r.code }}</span>
                                            <span v-if="r.kind === 'customer' && r.name" class="block truncate text-xs text-muted-foreground">{{
                                                r.name
                                            }}</span>
                                            <span v-if="r.detail" class="block truncate text-xs text-muted-foreground italic">{{ r.detail }}</span>
                                        </span>
                                    </button>
                                </li>
                            </ul>
                        </div>

                        <!-- One swipeable row on phones; wraps on desktop. -->
                        <div
                            class="pointer-events-auto -mx-2 flex scrollbar-none gap-2 overflow-x-auto px-2 pb-1 *:shrink-0 @2xl/map:mx-0 @2xl/map:flex-wrap @2xl/map:overflow-visible @2xl/map:px-0 @2xl/map:pb-0"
                        >
                            <!-- Mode switch: first in the row, so it stays in reach on phones too. iOS-style segmented control. -->
                            <div
                                role="group"
                                aria-label="Mode peta"
                                class="flex h-11 items-center gap-0.5 rounded-full map-glass p-1 @2xl/map:h-10"
                                :title="editing ? 'Simpan atau batalkan isian dulu untuk pindah mode' : undefined"
                            >
                                <MapToolButton
                                    v-for="v in mapViews"
                                    :key="v.key"
                                    variant="segment"
                                    :icon="viewIcons[v.key]"
                                    :label="v.label"
                                    :title="v.description"
                                    :active="mapView === v.key"
                                    :disabled="editing && mapView !== v.key"
                                    @click="setMapView(v.key)"
                                />
                            </div>
                            <MapToolButton v-if="!monitoring" :icon="Radar" label="Terdekat" title="Cari ODP terdekat" @click="startNearest" />
                            <MapToolButton v-if="monitoring" :icon="Ticket" label="Tiket" title="Tiket berjalan dari Ticketing" @click="startTickets">
                                <span
                                    v-if="openTicketCount"
                                    class="ml-1.5 rounded-full bg-red-600 px-1.5 text-[11px] leading-4 font-semibold text-white tabular-nums"
                                    :title="
                                        ticketsFiltered ? `${filteredTickets.length} dari ${openTicketCount} tiket tampil (filter aktif)` : undefined
                                    "
                                    >{{ ticketsFiltered ? `${filteredTickets.length}/${openTicketCount}` : openTicketCount }}</span
                                >
                            </MapToolButton>
                            <MapToolButton
                                :icon="locatingMe ? LoaderCircle : Crosshair"
                                :spin="locatingMe"
                                label="Lokasi saya"
                                :disabled="locatingMe"
                                @click="showMyLocation"
                            />
                            <MapToolButton
                                v-if="canFullscreen"
                                :icon="isFullscreen ? Minimize : Maximize"
                                :label="isFullscreen ? 'Keluar layar penuh' : 'Layar penuh'"
                                @click="toggleFullscreen()"
                            />
                            <div
                                v-if="!monitoring && can.edit"
                                role="group"
                                aria-label="Tambah ke peta"
                                class="flex h-11 items-center gap-0.5 rounded-full map-glass p-1 @2xl/map:h-10"
                            >
                                <MapToolButton variant="segment" accent :icon="Box" label="ODC" title="Tambah ODC" @click="startCreate('odc')" />
                                <MapToolButton
                                    variant="segment"
                                    accent
                                    :icon="CircleDot"
                                    label="ODP"
                                    title="Tambah ODP"
                                    @click="startCreate('odp')"
                                />
                                <MapToolButton
                                    variant="segment"
                                    accent
                                    :icon="Diamond"
                                    label="Joint/Roset"
                                    title="Tambah joint box atau roset"
                                    @click="startCreate('joint')"
                                />
                                <MapToolButton variant="segment" accent :icon="Spline" label="Kabel" title="Gambar kabel" @click="startCable()" />
                            </div>
                            <NativeSelect
                                v-if="areas.length > 1"
                                v-model="filters.area_id"
                                class="h-11 w-auto rounded-full border-0 map-glass px-4 @2xl/map:h-10"
                            >
                                <option :value="null">Semua area</option>
                                <option v-for="area in areas" :key="area.id" :value="area.id">{{ area.name }}</option>
                            </NativeSelect>
                            <NativeSelect
                                v-if="!monitoring"
                                v-model="filters.status"
                                class="h-11 w-auto rounded-full border-0 map-glass px-4 @2xl/map:h-10"
                            >
                                <option value="">Semua status</option>
                                <option value="aktif">Aktif</option>
                                <option value="rencana">Rencana</option>
                                <option value="rusak">Rusak</option>
                            </NativeSelect>
                        </div>
                    </div>

                    <!-- Legend: a small button until opened -->
                    <button
                        v-if="!legendOpen"
                        v-show="!toolbarHidden"
                        type="button"
                        title="Tampilkan legenda simbol"
                        class="absolute right-2 bottom-6 z-10 hidden items-center gap-1.5 rounded-full map-glass px-3 py-2 text-xs font-medium transition active:scale-95 @2xl/map:flex"
                        @click="legendOpen = true"
                    >
                        <ListTree class="size-4" />
                        Legenda
                        <ChevronUp class="size-3.5 text-muted-foreground" />
                    </button>
                    <div
                        v-else
                        v-show="!toolbarHidden"
                        class="absolute right-2 bottom-6 z-10 hidden max-h-[calc(100%-7rem)] space-y-0.5 overflow-y-auto rounded-2xl map-glass px-3 py-2.5 text-xs @2xl/map:block"
                    >
                        <button
                            type="button"
                            title="Kecilkan legenda"
                            class="-mx-1 mb-1 flex w-[calc(100%+0.5rem)] items-center gap-1.5 rounded-lg px-1 py-0.5 font-semibold text-muted-foreground hover:text-foreground"
                            @click="legendOpen = false"
                        >
                            <ListTree class="size-3.5" />
                            <span class="flex-1 text-left">Legenda</span>
                            <ChevronDown class="size-3.5" />
                        </button>
                        <template v-if="monitoring">
                            <div class="mb-1 font-semibold">Tiket berjalan</div>
                            <div v-for="(color, kind) in KIND_COLORS" :key="kind">
                                <span class="mr-1 inline-block size-2.5 rounded-full" :style="{ background: color }" />{{ ticketKindLabels[kind] }}
                            </div>
                            <div><span class="mr-1 inline-block size-2.5 rotate-45" :style="{ background: GAMAS_COLOR }" />Gamas</div>
                            <div>
                                <span class="mr-1 inline-block size-2.5 rounded-full border border-dashed border-current align-[-1px]" />Antrian
                            </div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full bg-green-600 align-[-1px]" />Teknisi di lokasi</div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full border-2 border-red-600 align-[-1px]" />ODP waspada</div>
                            <div class="mt-1 text-muted-foreground">Berkedip = prioritas tinggi</div>
                            <div class="mt-1.5 mb-1 font-semibold">ONU (NMS)</div>
                            <div v-for="o in onuLegend" :key="o.label">
                                <span class="mr-1 inline-block size-2.5 rounded-full align-[-1px]" :style="{ background: o.color }" />{{ o.label }}
                            </div>
                            <div>
                                <span class="mr-1 inline-block size-2.5 rounded-full border-2 border-dashed border-red-600 align-[-1px]" />ODP banyak
                                LOS
                            </div>
                            <div class="mt-1 text-muted-foreground">Berdenyut = baru turun (24 jam)</div>
                            <div class="text-muted-foreground">Peta jauh: hanya LOS & baru turun</div>
                            <div class="text-muted-foreground">
                                Mati lama: layer "ONU mati lama"<template v-if="mapOnus?.old_count"> ({{ mapOnus.old_count }})</template>
                            </div>
                        </template>
                        <template v-else>
                            <div class="mb-1 font-semibold">Okupansi ODP</div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full bg-green-600" />&lt; 50%</div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full bg-amber-500" />≥ 50%</div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full bg-red-600" />Penuh</div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full bg-gray-400" />Rencana</div>
                            <div><span class="mr-1 inline-block size-2.5 rounded-full bg-violet-600" />Rusak</div>
                            <div class="mt-1 flex items-center gap-1.5 text-muted-foreground">
                                <span class="inline-block size-3.5"><span class="odp-pin" style="--c: #f59e0b; --p: 60%" /></span>
                                Lingkar = port terpakai
                            </div>
                            <div class="mt-2 mb-1 font-semibold">Kabel</div>
                            <div v-for="(t, key) in cableTypes" :key="key">
                                <span class="mr-1 inline-block h-1 w-4 rounded-full align-middle" :style="{ background: t.color }" />{{ t.label }}
                            </div>
                        </template>
                    </div>

                    <div
                        v-if="truncated"
                        :class="toolbarOnMap && '@max-2xl/map:bottom-32'"
                        class="absolute bottom-6 left-1/2 z-10 w-max max-w-[90%] -translate-x-1/2 rounded-full map-glass px-3.5 py-1.5 text-xs font-medium text-amber-700 dark:text-amber-300"
                    >
                        Terlalu banyak titik di layar — perbesar peta untuk melihat semuanya.
                    </div>
                    <div
                        v-else-if="showCustomers && (zoom < CUSTOMER_MIN_ZOOM || customersTruncated)"
                        :class="toolbarOnMap && '@max-2xl/map:bottom-32'"
                        class="absolute bottom-6 left-1/2 z-10 w-max max-w-[90%] -translate-x-1/2 rounded-full map-glass px-3.5 py-1.5 text-xs font-medium text-teal-700 dark:text-teal-300"
                    >
                        {{
                            zoom < CUSTOMER_MIN_ZOOM
                                ? 'Perbesar peta untuk menampilkan pelanggan.'
                                : 'Terlalu banyak pelanggan di layar — sebagian tidak ditampilkan, perbesar peta.'
                        }}
                    </div>
                    <div
                        v-else-if="monitoring && (mapOnus?.truncated || (showOnuOld && mapOnus?.old_truncated))"
                        :class="toolbarOnMap && '@max-2xl/map:bottom-32'"
                        class="absolute bottom-6 left-1/2 z-10 w-max max-w-[90%] -translate-x-1/2 rounded-full map-glass px-3.5 py-1.5 text-xs font-medium text-red-700 dark:text-red-300"
                    >
                        Terlalu banyak ONU bermasalah untuk digambar semua — pilih area di atas untuk melihat semuanya.
                    </div>
                </div>

                <!-- Panel: bottom sheet on phones (half height so the map stays usable, tap the handle to expand), right column on desktop -->
                <aside
                    v-if="panelOpen"
                    class="map-panel absolute inset-x-0 bottom-0 z-20 overflow-y-auto overscroll-contain rounded-t-[28px] bg-background px-4 pb-[calc(env(safe-area-inset-bottom)+1rem)] shadow-[0_-8px_32px_rgb(0_0_0/0.18)] transition-[max-height] duration-300 ease-out md:static md:max-h-none md:w-96 md:rounded-none md:border-l md:p-4 md:shadow-none"
                    :class="sheetExpanded ? 'max-h-[88%]' : 'max-h-[45%]'"
                >
                    <button
                        type="button"
                        class="sticky top-0 z-10 -mx-4 mb-2 flex w-[calc(100%+2rem)] justify-center bg-background pt-2.5 pb-2 md:hidden"
                        :title="sheetExpanded ? 'Perkecil panel' : 'Perbesar panel'"
                        @click="sheetExpanded = !sheetExpanded"
                    >
                        <span class="h-[5px] w-9 rounded-full bg-muted-foreground/35" />
                    </button>
                    <div
                        v-if="
                            mode === 'detail' &&
                            loadingDetail &&
                            !popDetail &&
                            !odpDetail &&
                            !odcDetail &&
                            !jointDetail &&
                            !cableDetail &&
                            !customerDetail
                        "
                        class="flex items-center gap-2 text-sm text-muted-foreground"
                    >
                        <LoaderCircle class="size-4 animate-spin" /> Memuat…
                    </div>

                    <OdpPanel
                        v-else-if="mode === 'detail' && odpDetail"
                        :odp="odpDetail"
                        :can-edit="allowed.edit"
                        :can-delete="allowed.delete"
                        @close="closePanel"
                        @edit="startEdit"
                        @delete="destroy"
                        @open-port="(port) => (activePort = port)"
                        @refresh="refreshSelected"
                        @select-odc="(id) => select('odc', id, true)"
                        @select-cable="(id) => select('cable', id, true)"
                        @open-customer="(id) => select('customer', id, true)"
                    />

                    <CustomerPanel
                        v-else-if="mode === 'detail' && customerDetail"
                        :customer="customerDetail"
                        :can-edit="allowed.edit"
                        :can-delete="allowed.delete"
                        @close="closePanel"
                        @edit="startCustomerEdit"
                        @move="movingCustomer = customerDetail"
                        @refresh="refreshSelected"
                        @select-odp="(id) => select('odp', id, true)"
                        @select-cable="(id) => select('cable', id, true)"
                    />

                    <CustomerForm
                        v-else-if="mode === 'customer-form' && customerDetail"
                        :key="formKey"
                        :customer="customerDetail"
                        :initial="storedEdit?.change.payload"
                        :change-request-id="storedEdit?.changeRequestId"
                        :draft-id="storedEdit?.draftId"
                        :location="pick"
                        @locate="locate"
                        @clear-location="pick = null"
                        @saved="afterCustomerChange"
                        @cancel="afterCustomerChange"
                    />

                    <OdcPanel
                        v-else-if="mode === 'detail' && odcDetail"
                        :detail="odcDetail"
                        :can-edit="allowed.edit"
                        :can-delete="allowed.delete"
                        @close="closePanel"
                        @edit="startEdit"
                        @delete="destroy"
                        @add-odp="startCreate('odp', odcDetail.odc.id, odcDetail.odc)"
                        @refresh="refreshSelected"
                        @select-odp="(id) => select('odp', id, true)"
                        @select-pop="(id) => select('pop', id, true)"
                        @select-cable="(id) => select('cable', id, true)"
                    />

                    <JointPanel
                        v-else-if="mode === 'detail' && jointDetail"
                        :detail="jointDetail"
                        :can-edit="allowed.edit"
                        :can-delete="allowed.delete"
                        @close="closePanel"
                        @edit="startEdit"
                        @delete="destroy"
                        @refresh="refreshSelected"
                        @select-cable="(id) => select('cable', id, true)"
                    />

                    <PopPanel
                        v-else-if="mode === 'detail' && popDetail"
                        :pop="popDetail"
                        :can-edit="allowed.edit"
                        :can-manage="allowed.delete"
                        @close="closePanel"
                        @refresh="refreshSelected"
                        @edit-location="startPopEdit"
                        @add-olt="openOltForm(null)"
                        @edit-olt="openOltForm"
                        @delete-olt="deleteOlt"
                        @open-port="(olt, port) => (activeOltPort = { oltId: olt.id, portId: port.id })"
                        @select-odc="selectOdcFromPop"
                    />

                    <PopForm
                        v-else-if="mode === 'pop-form' && popDetail && pick"
                        :key="formKey"
                        :pop="popDetail"
                        :location="pick"
                        @locate="locate"
                        @saved="afterPopChange"
                        @cancel="afterPopChange"
                    />

                    <CablePanel
                        v-else-if="mode === 'detail' && cableDetail"
                        :cable="cableDetail"
                        :can-edit="allowed.edit"
                        :can-delete="allowed.delete"
                        @close="closePanel"
                        @edit="startCable(cableDetail)"
                        @delete="destroy"
                        @select-asset="(kind, id) => select(kind, id, true)"
                        @open-core="(core) => (activeCore = core)"
                    />

                    <CableForm
                        v-else-if="mode === 'cable' && draft"
                        :key="formKey"
                        :cable="editingCable"
                        :path="draft"
                        :from="draftFrom"
                        :to="draftTo"
                        :stops="draftStops"
                        :areas="areas"
                        :can-choose-area="can.chooseArea"
                        :default-area-id="editingCable?.area_id ?? defaultAreaId"
                        :initial="storedEdit?.change.payload"
                        :change-request-id="storedEdit?.changeRequestId"
                        :draft-id="storedEdit?.draftId"
                        @undo="undoCablePoint"
                        @clear="clearCable"
                        @saved="onCableSaved"
                        @cancel="onCableCancel"
                    />

                    <AssetForm
                        v-else-if="mode === 'form' && pick"
                        :key="formKey"
                        :kind="formKind"
                        :asset="formAsset"
                        :location="pick"
                        :areas="areas"
                        :can-choose-area="can.chooseArea"
                        :default-area-id="formAsset?.area_id ?? defaultAreaId"
                        :default-odc-id="formDefaultOdcId"
                        :draft-odcs="draftOdcOptions"
                        :initial="storedEdit?.change.payload"
                        :change-request-id="storedEdit?.changeRequestId"
                        :draft-id="storedEdit?.draftId"
                        @locate="locate"
                        @saved="onFormSaved"
                        @cancel="onFormCancel"
                    />

                    <DraftPanel
                        v-else-if="mode === 'draft' && selectedDraft"
                        :key="selectedDraft.id"
                        :item="selectedDraft"
                        :photos="draftPhotos"
                        :own="ownDrafts"
                        @close="closePanel"
                        @edit="editDraft(selectedDraft)"
                        @discard="discardDraft(selectedDraft)"
                        @changed="loadDrafts"
                    />

                    <TicketPanel
                        v-else-if="mode === 'tickets'"
                        v-model:filter="ticketFilter"
                        :data="liveTickets"
                        :loading="ticketsLoading"
                        :now="ticketsNow"
                        @open="
                            (number) => {
                                sheetExpanded = false;
                                mapRef?.openTicket(number);
                            }
                        "
                        @refresh="loadTickets"
                        @close="closePanel"
                    />

                    <NearestPanel
                        v-else-if="mode === 'nearest'"
                        v-model:radius="nearestRadius"
                        :point="nearestPoint"
                        :results="nearestResults"
                        :loading="nearestLoading"
                        :error="nearestError"
                        :warning="nearestWarning"
                        @use-gps="nearestFromGps"
                        @locate="nearestFromText"
                        @select="(odp) => select('odp', odp.id, true)"
                        @close="closePanel"
                    />
                </aside>
            </div>
        </div>

        <PortDialog
            :port="activePort"
            :odp-code="odpDetail?.code ?? ''"
            :initial="storedEdit?.change.payload"
            :change-request-id="storedEdit?.changeRequestId"
            :draft-id="storedEdit?.draftId"
            @saved="onPortSaved"
            @close="closePort"
        />
        <CoreDialog
            v-if="cableDetail"
            :cable="cableDetail"
            :core="activeCore"
            :can-edit="allowed.edit"
            @saved="
                activeCore = null;
                refreshSelected();
            "
            @close="activeCore = null"
            @select-cable="
                (id) => {
                    activeCore = null;
                    select('cable', id, true);
                }
            "
            @select-asset="
                (kind, id) => {
                    activeCore = null;
                    select(kind, id, true);
                }
            "
        />
        <MoveCustomerDialog :customer="movingCustomer" @moved="onCustomerMoved" @close="movingCustomer = null" />
        <OltForm :pop-id="oltFormPopId" :olt="editingOlt" @saved="afterPopChange" @close="oltFormPopId = null" />
        <OltPortDialog
            :pop="popDetail"
            :olt="activeOlt"
            :port="activePonPort"
            :can-edit="allowed.edit"
            :can-manage="allowed.delete"
            @changed="afterPopChange"
            @select-odc="selectOdcFromPop"
            @close="activeOltPort = null"
        />
    </AppLayout>
</template>
