<?php

namespace App\Http\Controllers\Api;

use App\Enums\PortStatus;
use App\Http\Controllers\Controller;
use App\Models\Cable;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\OdpPort;
use App\Services\CoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Network data for the Ticketing app (contract: docs/API-INTEGRASI-TICKETING.md, section 5).
 * FiberMap is the reference for this data; names, phones and addresses are not sent (Ticketing owns them).
 * Requests carry no user, so no area scope applies: the integration token sees every area.
 */
class NetworkController extends Controller
{
    /** 5.1 — where a customer is connected: POP, OLT PON, ODC, ODP port, drop cable, ONT. */
    public function customer(string $code): JsonResponse
    {
        $customer = Customer::where('customer_code', $code)
            ->with(['area:id,code,name', 'port.odp.odc.oltPort.olt:id,code'])
            ->first();

        $port = $customer?->port;
        if (! $port?->odp) {
            return response()->json(['message' => 'Pelanggan tidak ada di FiberMap atau belum terpasang di port ODP.'], 404);
        }

        $odp = $port->odp;
        $odc = $odp->odc;
        $pon = $odc?->oltPort;
        $usage = $odp->ports()->get(['status']);
        $used = $usage->where('status', '!=', PortStatus::Kosong)->count();
        $drop = Cable::reaching($customer)->where('type', 'drop')->orderBy('id')->first(['id', 'code', 'cores', 'length_m']);

        return response()->json([
            'customer_code' => $customer->customer_code,
            'lat' => $customer->lat,
            'lng' => $customer->lng,
            'ont_sn' => $customer->ont_sn,
            'package' => $customer->package,
            'pop' => $customer->area ? ['code' => $customer->area->code, 'name' => $customer->area->name] : null,
            'olt' => $pon?->olt ? ['code' => $pon->olt->code, 'pon' => "{$pon->slot}/{$pon->port}"] : null,
            'odc' => $odc ? ['code' => $odc->code, 'splitter_ratio' => $odc->splitter_ratio, 'port' => $odp->odc_port] : null,
            'odp' => [
                'code' => $odp->code,
                'lat' => $odp->lat,
                'lng' => $odp->lng,
                'splitter_ratio' => $odp->splitter_ratio,
                'port' => $port->number,
                'used_ports' => $used,
                'capacity' => $odp->capacity,
                'status' => $odp->status->value,
            ],
            'drop_cable' => $drop ? ['code' => $drop->code, 'cores' => $drop->cores, 'length_m' => (int) round($drop->length_m)] : null,
            'updated_at' => collect([$customer->updated_at, $port->updated_at, $odp->updated_at])->filter()->max()?->toIso8601String(),
        ]);
    }

    /** 5.2 — every port of an ODP and the customer code on it, e.g. to see who an outage hits. */
    public function odpCustomers(string $code): JsonResponse
    {
        $odp = Odp::where('code', $code)->with('ports.customer:id,customer_code')->first();
        if (! $odp) {
            return response()->json(['message' => 'ODP tidak ditemukan.'], 404);
        }

        return response()->json([
            'odp' => ['code' => $odp->code, 'status' => $odp->status->value, 'capacity' => $odp->capacity],
            'customers' => $odp->ports->map(fn (OdpPort $port) => [
                'port' => $port->number,
                'customer_code' => $port->customer?->customer_code,
                'port_status' => $port->status->value,
            ])->values(),
        ]);
    }

    /** 5.3 — the coverage check of the Cek Coverage page, for a new installation ticket. */
    public function coverage(Request $request, CoverageService $coverage): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $result = $coverage->check((float) $data['lat'], (float) $data['lng']);
        $odp = fn (?array $o) => $o ? [
            'code' => $o['code'],
            'distance' => (int) round($o['distance']),
            'free_ports' => $o['free_ports'],
            'lat' => $o['lat'],
            'lng' => $o['lng'],
        ] : null;

        return response()->json([
            'status' => $result['status'],
            'radius' => $result['radius'],
            'distance_mode' => $result['distance_mode'],
            // The closest ODP with a free port, else the closest full one, else the closest free one beyond the radius.
            'nearest' => $odp($result['available'][0] ?? $result['full'][0] ?? $result['nearest_outside']),
            'available' => array_map($odp, $result['available']),
        ]);
    }
}
