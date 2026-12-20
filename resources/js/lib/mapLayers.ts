/** The two modes of the network map: the network itself, or what is happening on it (running tickets). */
export type MapView = 'infra' | 'monitoring';

/** Monitoring mode ticks: the network is a faded backdrop there, without joints and guide lines. */
export interface MonitoringLayerPrefs {
    tickets: boolean;
    onus: boolean;
    onus_old: boolean;
    cables: boolean;
    pops: boolean;
    odcs: boolean;
    odps: boolean;
    customers: boolean;
}

/** Which layers the network map starts with (Pengaturan → Peta). Mirrors App\Support\MapLayers. */
export interface MapLayerPrefs {
    base: 'peta' | 'satelit';
    cables: boolean;
    pops: boolean;
    odcs: boolean;
    odps: boolean;
    joints: boolean;
    links: boolean;
    customers: boolean;
    cluster: boolean;
    monitoring: MonitoringLayerPrefs;
}

export type MapLayerToggle = Exclude<keyof MapLayerPrefs, 'base' | 'monitoring'>;
export type MonitoringLayerToggle = keyof MonitoringLayerPrefs;

/** Same names as the layer menu on the map, so the settings page reads the same. */
export const mapLayerToggles: { key: MapLayerToggle; label: string; description: string }[] = [
    { key: 'cables', label: 'Kabel', description: 'Jalur kabel yang sudah digambar.' },
    { key: 'pops', label: 'POP', description: 'Lokasi POP / OLT.' },
    { key: 'odcs', label: 'ODC', description: 'Semua titik ODC.' },
    { key: 'odps', label: 'ODP', description: 'Semua titik ODP.' },
    { key: 'joints', label: 'Joint/Roset', description: 'Joint box dan roset di jalur kabel.' },
    { key: 'links', label: 'Garis bantu', description: 'Garis lurus ODC → ODP.' },
    { key: 'customers', label: 'Pelanggan', description: 'Titik pelanggan, tampil saat peta diperbesar.' },
    { key: 'cluster', label: 'Kelompokkan ODP', description: 'ODP yang berdekatan digabung jadi satu lingkaran berangka (kedua mode).' },
];

export const monitoringLayerToggles: { key: MonitoringLayerToggle; label: string; description: string }[] = [
    { key: 'tickets', label: 'Tiket berjalan', description: 'Tiket gangguan, PSB dan gamas yang masih berjalan di Ticketing.' },
    {
        key: 'onus',
        label: 'ONU bermasalah',
        description:
            'Pelanggan yang ONU-nya LOS, redamannya buruk, atau baru turun dalam 24 jam (dari NMS). Saat peta jauh hanya LOS dan yang baru turun.',
    },
    {
        key: 'onus_old',
        label: 'ONU mati lama',
        description:
            'Dying Gasp / Offline yang sudah lebih dari 24 jam, kebanyakan pelanggan yang sudah berhenti. Kecil dan pudar, tampil saat peta diperbesar.',
    },
    { key: 'cables', label: 'Kabel', description: 'Jalur kabel, tipis dan abu-abu sebagai latar.' },
    { key: 'pops', label: 'POP', description: 'Lokasi POP / OLT, dipudarkan.' },
    { key: 'odcs', label: 'ODC', description: 'Titik ODC, dipudarkan.' },
    { key: 'odps', label: 'ODP', description: 'Titik ODP, dipudarkan. ODP dengan beberapa tiket gangguan tetap diberi cincin merah.' },
    { key: 'customers', label: 'Pelanggan', description: 'Titik pelanggan, tampil saat peta diperbesar.' },
];

export const mapViews: { key: MapView; label: string; description: string }[] = [
    { key: 'infra', label: 'Infrastruktur', description: 'Jaringan: kabel, ODC, ODP, joint, dan alat edit.' },
    { key: 'monitoring', label: 'Monitoring', description: 'Tiket berjalan di atas jaringan yang dipudarkan, tanpa alat edit.' },
];
