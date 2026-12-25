/** ONU status from the Provolt NMS, as GET /monitoring/onus returns it (App\Http\Controllers\OnuMonitorController). */
export interface OnuRow {
    id: number;
    olt: string | null;
    pon_port: string;
    onu_number: number;
    serial_number: string | null;
    name: string | null;
    status: string;
    status_code: number;
    rx_power: number | null;
    tx_power: number | null;
    status_changed_at: string | null;
    matched_by: 'sn' | 'perangkat' | 'nama' | 'tiket' | null;
    customer: { id: number; name: string; code: string | null } | null;
    odp: { id: number; code: string; port: number } | null;
}

export interface PonOutage {
    nms_olt_id: number;
    olt: string | null;
    pon_port: string;
    los: number;
    total: number;
    since: string | null;
}

export interface OdpOutage {
    odp_id: number;
    code: string;
    los: number;
    since: string | null;
}

export interface NmsOltRow {
    id: number;
    name: string;
    model: string | null;
    online: boolean;
    watcher: string | null;
    onu_count: number;
    olt_id: number | null;
}

export interface OnuStatus {
    configured: boolean;
    synced_at: string | null;
    /** Provolt's webhook: enabled when its secret is set, last_at = the last delivery received. */
    webhook: { enabled: boolean; last_at: string | null };
    stale: boolean;
    error: string | null;
    thresholds: { bad_rx: number; pon_outage: number; odp_outage: number; recent_hours: number };
    summary: {
        total: number;
        online: number;
        los: number;
        dying_gasp: number;
        offline: number;
        auth_failed: number;
        bad_rx: number;
        matched: number;
        problems: number;
        recent: number;
    };
    pon_outages: PonOutage[];
    odp_outages: OdpOutage[];
    /** One page of the chosen filter. */
    problems: OnuRow[];
    page: { current: number; last: number; total: number };
    results: OnuRow[] | null;
    olts: { nms: NmsOltRow[]; fibermap: { id: number; code: string; area: string | null }[] } | null;
}

/** A customer on the "ONU bermasalah" map layer (GET /map/onus). */
export interface OnuMapItem {
    customer_id: number;
    name: string;
    customer_code: string | null;
    lat: number;
    lng: number;
    status_code: number;
    status: string;
    rx_power: number | null;
    status_changed_at: string | null;
    /** Went down within the recent window (24 h): pulses on the map. */
    recent: boolean;
}

export interface OnuMapData {
    configured: boolean;
    synced_at: string | null;
    bad_rx: number;
    problems: OnuMapItem[];
    /** More problems than the layer draws. */
    truncated: boolean;
    /** "ONU mati lama": only when asked for (old=1). */
    old: OnuMapItem[] | null;
    old_count: number;
    old_truncated: boolean;
    odp_outages: OdpOutage[];
}

/** The customer's ONU in the customer panel. */
export interface OnuPanel {
    id: number;
    olt: string | null;
    pon_port: string;
    onu_number: number;
    serial_number: string | null;
    name: string | null;
    status: string;
    status_code: number;
    rx_power: number | null;
    tx_power: number | null;
    status_changed_at: string | null;
    matched_by: 'sn' | 'perangkat' | 'nama' | 'tiket' | null;
    updated_at: string | null;
    events: { from: string | null; to: string; to_code: number; at: string }[];
}

export const ONU_ONLINE = 4;

/** Down: LOS, Dying Gasp, Auth Failed, Offline. */
export const ONU_DOWN = [2, 5, 6, 7];

/** Colors per Provolt status code; LOS (cable cut / no light) is the loudest. */
export const ONU_STATUS_COLORS: Record<number, string> = {
    1: '#2563eb', // Logging
    2: '#dc2626', // LOS
    3: '#2563eb', // Sync
    4: '#16a34a', // Online
    5: '#7c3aed', // Dying Gasp (power off at the customer)
    6: '#d97706', // Auth Failed
    7: '#6b7280', // Offline
};
export const BAD_RX_COLOR = '#ea580c';

export const onuStatusColor = (code: number) => ONU_STATUS_COLORS[code] ?? '#6b7280';

/** A weak signal: online, but received power below the threshold. */
export const isBadRx = (onu: OnuRow, threshold: number) => onu.status_code === ONU_ONLINE && onu.rx_power !== null && onu.rx_power < threshold;

export const formatDbm = (value: number | null) => (value === null ? '—' : `${value.toFixed(1).replace('.', ',')} dBm`);

export const matchLabels: Record<NonNullable<OnuRow['matched_by']>, string> = {
    sn: 'SN di FiberMap',
    perangkat: 'SN di Ticketing',
    nama: 'Nama port:ONU',
    tiket: 'Nama di Ticketing',
};
