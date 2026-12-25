<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\TicketingCustomer;
use App\Models\TicketingDevice;
use App\Models\TicketingSyncRun;
use App\Services\CoverageService;
use App\Services\GeoService;
use App\Services\TicketingSync;
use App\Support\OntSerial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin page of the Ticketing integration: sync status, and FiberMap customers that are not linked yet
 * or whose location / ODP port differs from Ticketing (FiberMap stays the reference for both), and ONT SNs that
 * the sync could not fill from Ticketing's devices.
 */
class TicketingController extends Controller
{
    public const TABS = ['belum-tertaut', 'beda-lokasi', 'beda-odp', 'beda-sn', 'belum-dipasang'];

    /** Locations further apart than this are listed as different. */
    public const LOCATION_TOLERANCE_M = 20;

    private const PER_PAGE = 50;

    public function index(Request $request, TicketingSync $sync): Response
    {
        $filters = $request->validate([
            'tab' => ['nullable', 'in:'.implode(',', self::TABS)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tab = $filters['tab'] ?? self::TABS[0];
        $q = $filters['q'] ?? null;

        $linked = $this->linkedCustomers()->count();
        $total = Customer::count();

        return Inertia::render('admin/Ticketing', [
            'configured' => $sync->configured(),
            'lastRun' => $this->runData(TicketingSyncRun::latest('id')->first()),
            'lastSuccess' => $this->runData(TicketingSyncRun::whereNull('error')->whereNotNull('finished_at')->latest('id')->first()),
            'summary' => [
                'ticketing' => TicketingCustomer::count(),
                'customers' => $total,
                'linked' => $linked,
                'unlinked' => $total - $linked,
                'not_installed' => TicketingCustomer::unlinked()->count(),
                'devices' => TicketingDevice::installed()->count(),
            ],
            'tab' => $tab,
            'filters' => ['q' => $q],
            'tolerance' => self::LOCATION_TOLERANCE_M,
            'rows' => match ($tab) {
                'belum-tertaut' => $this->unlinked($q),
                'beda-lokasi' => $this->paginate($this->locationDiffs($q), $request),
                'beda-odp' => $this->paginate($this->networkDiffs($q), $request),
                'beda-sn' => $this->paginate($this->serialDiffs($q), $request),
                'belum-dipasang' => TicketingCustomer::unlinked()->search($q)->orderBy('name')
                    ->paginate(self::PER_PAGE)->withQueryString()
                    ->through(fn (TicketingCustomer $t) => $t->only('ticketing_id', 'name', 'phone', 'address', 'lat', 'lng')),
            },
        ]);
    }

    /** Documentation page of FiberMap's /api/v1 for the Ticketing app; never shows the token itself. */
    public function apiDocs(CoverageService $coverage): Response
    {
        return Inertia::render('admin/ApiDocs', [
            'baseUrl' => rtrim(url('/api/v1'), '/'),
            'tokenConfigured' => filled(config('services.fibermap_api.token')),
            'coverageRadius' => $coverage->radius(),
        ]);
    }

    /** "Sinkron sekarang": changed customers since the last sync (a full one when there was none). */
    public function sync(Request $request, TicketingSync $sync): RedirectResponse
    {
        if (! $sync->configured()) {
            return back()->with('noticeError', 'Token API Ticketing belum diatur di .env (TICKETING_API_TOKEN).');
        }

        $run = $sync->run($request->boolean('full'), $request->user()->id);

        return $run->error
            ? back()->with('noticeError', $run->error)
            : back()->with('notice', "Sinkron selesai: {$run->fetched} diambil, {$run->created} baru, {$run->changed} berubah, {$run->customers_updated} pelanggan FiberMap diperbarui, {$run->customers_added} pelanggan FiberMap baru, {$run->serials_filled} SN ONT diisi ({$run->devices_fetched} perangkat diambil).");
    }

    /** Links a FiberMap customer to a Ticketing customer: its code becomes the Ticketing id and the master fields follow. */
    public function link(Request $request, TicketingSync $sync): RedirectResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'ticketing_id' => ['required', 'string', 'max:50'],
        ]);

        $customer = Customer::findOrFail($data['customer_id']);
        $ticketing = TicketingCustomer::where('ticketing_id', $data['ticketing_id'])->firstOrFail();

        if ($customer->ticketing()->exists()) {
            throw ValidationException::withMessages(['ticketing_id' => "{$customer->name} sudah tertaut ke Ticketing."]);
        }
        $taken = Customer::withoutGlobalScope('area')->where('customer_code', $ticketing->ticketing_id)->first();
        if ($taken) {
            throw ValidationException::withMessages(['ticketing_id' => "ID {$ticketing->ticketing_id} sudah dipakai pelanggan FiberMap lain ({$taken->name})."]);
        }

        // Logged as the admin's change (not muted like the scheduled sync).
        $customer->customer_code = $ticketing->ticketing_id;
        $customer->fill($ticketing->masterValues());
        if (($customer->lat === null || $customer->lng === null) && $ticketing->lat !== null && $ticketing->lng !== null) {
            $customer->lat = $ticketing->lat;
            $customer->lng = $ticketing->lng;
        }
        // The ONT SN follows the same rule as the sync: only an empty one (or a swapped modem) is filled.
        $serial = $sync->serialFor($customer);
        if ($serial !== null) {
            $customer->ont_sn = mb_substr($serial, 0, 50);
        }
        $customer->save();

        return back()->with('notice', "{$customer->name} tertaut ke Ticketing ({$ticketing->ticketing_id}).");
    }

    /** FiberMap customers linked to a Ticketing customer (customer_code = ticketing_id). */
    private function linkedCustomers(): Builder
    {
        return Customer::query()->whereIn('customer_code', TicketingCustomer::select('ticketing_id'));
    }

    private function unlinked(?string $q): LengthAwarePaginator
    {
        return Customer::query()
            ->where(fn (Builder $w) => $w->whereNull('customer_code')
                ->orWhereNotIn('customer_code', TicketingCustomer::select('ticketing_id')))
            ->when($q, fn (Builder $w) => $this->searchCustomers($w, $q))
            ->with(['area:id,name', 'port.odp:id,code'])
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Customer $c) => [
                ...$c->only('id', 'name', 'customer_code', 'phone', 'address', 'lat', 'lng'),
                'area' => $c->area?->name,
                'odp' => $c->port?->odp?->code,
                'port' => $c->port?->number,
            ]);
    }

    /** Linked customers whose FiberMap and Ticketing locations are more than the tolerance apart, furthest first. */
    private function locationDiffs(?string $q): Collection
    {
        return $this->linkedCustomers()
            ->whereNotNull('lat')
            ->when($q, fn (Builder $w) => $this->searchCustomers($w, $q))
            ->with(['ticketing', 'port.odp:id,code'])
            ->get()
            ->filter(fn (Customer $c) => $c->ticketing?->lat !== null && $c->ticketing->lng !== null)
            ->map(fn (Customer $c) => [
                ...$c->only('id', 'name', 'customer_code', 'lat', 'lng'),
                'odp' => $c->port?->odp?->code,
                'ticketing_lat' => $c->ticketing->lat,
                'ticketing_lng' => $c->ticketing->lng,
                'distance_m' => (int) round(GeoService::distance($c->lat, $c->lng, $c->ticketing->lat, $c->ticketing->lng)),
            ])
            ->filter(fn (array $row) => $row['distance_m'] > self::LOCATION_TOLERANCE_M)
            ->sortByDesc('distance_m')
            ->values();
    }

    /** Linked customers whose ODP/port in Ticketing differs from FiberMap's (FiberMap is the reference). */
    private function networkDiffs(?string $q): Collection
    {
        return $this->linkedCustomers()
            ->when($q, fn (Builder $w) => $this->searchCustomers($w, $q))
            ->with(['ticketing', 'port.odp:id,code'])
            ->orderBy('name')
            ->get()
            ->map(function (Customer $c) {
                $network = $c->ticketing?->network ?? [];
                $tOdp = is_scalar($network['odp'] ?? null) ? trim((string) $network['odp']) : '';
                $tPort = is_numeric($network['odp_port'] ?? null) ? (int) $network['odp_port'] : null;
                $odp = $c->port?->odp?->code;
                $port = $c->port?->number;

                $same = $tOdp !== '' && $odp !== null && strcasecmp($tOdp, $odp) === 0 && $tPort === $port;
                if ($same || ($tOdp === '' && $odp === null)) {
                    return null;
                }

                return [
                    ...$c->only('id', 'name', 'customer_code'),
                    'odp' => $odp,
                    'port' => $port,
                    'ticketing_odp' => $tOdp === '' ? null : $tOdp,
                    'ticketing_port' => $tPort,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Linked customers whose ONT SN the sync leaves alone although Ticketing has a device for them: the SN in
     * FiberMap is not one Ticketing knows at that customer, or Ticketing has several devices installed there.
     */
    private function serialDiffs(?string $q): Collection
    {
        $installed = TicketingDevice::installed()->whereNotNull('ticketing_customer_id')
            ->orderByDesc('installed_at')->get()->groupBy('ticketing_customer_id');

        return $this->linkedCustomers()
            ->whereIn('customer_code', $installed->keys()->all())
            ->when($q, fn (Builder $w) => $this->searchCustomers($w, $q))
            ->with('port.odp:id,code')
            ->orderBy('name')
            ->get()
            ->map(function (Customer $c) use ($installed) {
                $devices = $installed->get((string) $c->customer_code, collect());
                $current = OntSerial::key($c->ont_sn);
                $known = $current !== null && $devices->contains('sn_key', $current);

                if ($devices->count() === 1 && ($known || $current === null)) {
                    return null;
                }

                return [
                    ...$c->only('id', 'name', 'customer_code', 'ont_sn'),
                    'odp' => $c->port?->odp?->code,
                    'port' => $c->port?->number,
                    'reason' => $devices->count() > 1 ? 'banyak' : 'beda',
                    'devices' => $devices->map(fn (TicketingDevice $d) => [
                        'serial_number' => $d->serial_number,
                        'item_name' => $d->item_name,
                        'installed_at' => $d->installed_at?->toDateString(),
                    ])->values(),
                ];
            })
            ->filter()
            ->values();
    }

    private function searchCustomers(Builder $query, string $q): void
    {
        $like = '%'.addcslashes($q, '\\%_').'%';
        $query->where(fn (Builder $w) => $w->where('name', 'like', $like)
            ->orWhere('customer_code', 'like', $like)
            ->orWhere('phone', 'like', $like)
            ->orWhere('address', 'like', $like));
    }

    private function paginate(Collection $rows, Request $request): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query('page', 1));

        return new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);
    }

    private function runData(?TicketingSyncRun $run): ?array
    {
        return $run ? [
            ...$run->only('mode', 'fetched', 'created', 'changed', 'customers_updated', 'customers_added', 'devices_fetched', 'serials_filled', 'error'),
            'started_at' => $run->started_at->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'by' => $run->user?->name,
        ] : null;
    }
}
