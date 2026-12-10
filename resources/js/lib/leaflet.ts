// Leaflet assigns window.L when it loads, which the markercluster plugin extends.
import { cableTypes } from '@/lib/cables';
import L from 'leaflet';
import 'leaflet.markercluster';

import 'leaflet.markercluster/dist/MarkerCluster.css';
import 'leaflet.markercluster/dist/MarkerCluster.Default.css';
import 'leaflet/dist/leaflet.css';
import '../../css/map-icons.css';

export default L;
export { cableTypes, formatLength, pathLength } from '@/lib/cables';

export const baseLayers = () => ({
    Peta: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 20,
        maxNativeZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
    }),
    Satelit: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        maxZoom: 20,
        maxNativeZoom: 19,
        attribution: 'Tiles &copy; Esri',
    }),
});

/**
 * Marker color for an ODP: green below half full, amber while ports remain, red when full.
 */
export function odpColor(odp: { status: string; capacity: number; used_ports: number }): string {
    if (odp.status === 'rusak') return '#7c3aed';
    if (odp.status === 'rencana') return '#9ca3af';
    if (odp.used_ports >= odp.capacity) return '#dc2626';
    if (odp.used_ports / odp.capacity >= 0.5) return '#f59e0b';
    return '#16a34a';
}

const odpIcons = new Map<string, L.DivIcon>();

/**
 * ODP marker (see map-icons.css): the ring fills with the share of used ports.
 * Icons are cached per color, fill step and selection, so markers share a handful of icon objects.
 */
export function odpIcon(odp: { status: string; capacity: number; used_ports: number }, selected = false): L.DivIcon {
    const color = odpColor(odp);
    // Rounded to 5% steps: invisible at this size, and keeps the cache small.
    const percent = odp.capacity > 0 ? Math.min(100, Math.round((odp.used_ports / odp.capacity) * 20) * 5) : 0;
    const key = `${color}|${percent}|${selected}`;

    let icon = odpIcons.get(key);
    if (!icon) {
        const size = selected ? 24 : 18;
        icon = L.divIcon({
            className: 'net-icon',
            html: `<div class="odp-pin${selected ? ' is-selected' : ''}" style="--c:${color};--p:${percent}%"></div>`,
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
        });
        odpIcons.set(key, icon);
    }
    return icon;
}

export function odcIcon(status: string, selected = false): L.DivIcon {
    const size = selected ? 26 : 20;
    const color = status === 'rusak' ? '#7c3aed' : status === 'rencana' ? '#9ca3af' : '#1d4ed8';
    return L.divIcon({
        className: 'net-icon',
        html: `<div${selected ? ' class="is-selected"' : ''} style="width:${size}px;height:${size}px;border-radius:4px;background:${color};border:${selected ? 3 : 2}px solid #fff;box-shadow:0 0 0 1px rgba(0,0,0,.35);color:#fff;font:700 9px/1 sans-serif;display:flex;align-items:center;justify-content:center">ODC</div>`,
        iconSize: [size, size],
        iconAnchor: [size / 2, size / 2],
    });
}

const popIcons = new Map<string, L.DivIcon>();

/**
 * POP marker (see map-icons.css): a dark badge, larger than ODC/ODP since it is where the network starts.
 */
export function popIcon(selected = false): L.DivIcon {
    const key = String(selected);
    let icon = popIcons.get(key);
    if (!icon) {
        const size = selected ? 36 : 30;
        icon = L.divIcon({
            className: 'net-icon',
            html: `<div class="pop-pin${selected ? ' is-selected' : ''}">POP</div>`,
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
        });
        popIcons.set(key, icon);
    }
    return icon;
}

export function cableStyle(cable: { type: string; status: string }, selected = false): L.PolylineOptions {
    const type = cableTypes[cable.type] ?? cableTypes.distribusi;
    return {
        color: cable.status === 'rusak' ? '#7c3aed' : type.color,
        weight: type.weight + (selected ? 3 : 0),
        opacity: selected ? 1 : 0.85,
        dashArray: cable.status === 'rencana' ? '8 6' : undefined,
        lineCap: 'round',
        lineJoin: 'round',
    };
}

export const vertexIcon = L.divIcon({
    className: '',
    html: '<div style="width:12px;height:12px;border-radius:3px;background:#fff;border:2px solid #e11d48;box-shadow:0 0 0 1px rgba(0,0,0,.3)"></div>',
    iconSize: [12, 12],
    iconAnchor: [6, 6],
});

export const pickIcon = L.divIcon({
    className: '',
    html: '<div style="width:28px;height:28px;border-radius:9999px 9999px 9999px 0;transform:rotate(-45deg);background:#e11d48;border:3px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.5)"></div>',
    iconSize: [28, 28],
    iconAnchor: [14, 28],
});

/** A drawn cable vertex attached to a POP/ODC/ODP: round and green, so connections stand out from plain bends. */
export const linkedVertexIcon = L.divIcon({
    className: '',
    html: '<div style="width:16px;height:16px;border-radius:9999px;background:#16a34a;border:3px solid #fff;box-shadow:0 0 0 1px rgba(0,0,0,.4)"></div>',
    iconSize: [16, 16],
    iconAnchor: [8, 8],
});

/** Halfway along a drawn cable segment: dragging or tapping it adds a point there. */
export const midpointIcon = L.divIcon({
    className: '',
    html: '<div style="width:10px;height:10px;border-radius:2px;background:rgba(255,255,255,.75);border:1.5px solid rgba(225,29,72,.6)"></div>',
    iconSize: [10, 10],
    iconAnchor: [5, 5],
});

/**
 * Joint box / rosette marker: a small diamond (joint box) or circle (rosette) in teal, labelled JB/RS.
 */
export function jointIcon(type: string, status: string, selected = false): L.DivIcon {
    const size = selected ? 24 : 18;
    const color = status === 'rusak' ? '#7c3aed' : status === 'rencana' ? '#9ca3af' : '#0f766e';
    const roset = type === 'roset';
    const shape = roset ? 'border-radius:9999px' : 'border-radius:3px;transform:rotate(45deg)';
    const label = roset ? 'RS' : 'JB';
    return L.divIcon({
        className: 'net-icon joint-icon',
        html:
            `<div style="width:${size}px;height:${size}px;${shape};background:${color};border:${selected ? 3 : 2}px solid #fff;box-shadow:0 0 0 1px rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center">` +
            `<span style="${roset ? '' : 'transform:rotate(-45deg);'}color:#fff;font:700 7px/1 sans-serif">${label}</span></div>`,
        iconSize: [size, size],
        iconAnchor: [size / 2, size / 2],
    });
}
