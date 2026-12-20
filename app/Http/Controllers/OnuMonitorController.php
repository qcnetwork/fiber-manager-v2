<?php

namespace App\Http\Controllers;

use App\Exceptions\ProvoltApiException;
use App\Models\NmsOlt;
use App\Models\Olt;
use App\Models\Onu;
use App\Models\Setting;
use App\Services\NmsSync;
use App\Services\ProvoltApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The ONU tab of the Monitoring page: ONU status copied from the Provolt NMS every two minutes (nms:sinkron),
 * mass outages per PON port and per ODP, the ONUs that are down or have a weak signal, and a refresh of one ONU.
 * "New" means went down within services.provolt.recent_hours: many ONUs stay down for months (customers who left),
 * and only fresh ones point at an outage. Before the first change is seen after the first sync, nothing is new.
 */
class OnuMonitorController extends Controller
{
    /** The copy counts as old when the last good sync is older than this. */
    private const STALE_MINUTES = 10;

    /** Rows per page of the problem list on the Monitoring page. */
    private const PAGE_SIZE = 100;

    /** Markers per map layer; more and the layer says so instead of silently leaving some out. */
    private const MAP_LIMIT = 3000;

    /** Filters of the problem list (the summary tiles). */
    public const FILTERS = ['baru', 'semua', 'los', 'dying', 'offline', 'auth', 'rx'];

    public function index(Request $request, ProvoltApi $api): JsonResponse
    {
        $user = $request->user();
        $params = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'in:'.implode(',', self::FILTERS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $q = trim((string) ($params['q'] ?? ''));
        $badRx = (float) config('services.provolt.bad_rx');
        $visible = fn () => Onu::query()->visibleTo($user);
        $recent = now()->subHours((int) config('services.provolt.recent_hours'));

        $lastSync = Setting::get(NmsSync::LAST_SYNC_KEY);
        $lastAttempt = Setting::get(NmsSync::LAST_ATTEMPT_KEY);
        $error = Setting::get(NmsSync::LAST_ERROR_KEY);

        $byStatus = $visible()->selectRaw('status_code, count(*) as n')->groupBy('status_code')->pluck('n', 'status_code');

        // One page of the chosen filter: newest changes first, ONUs down since before the first sync last.
        $problems = $this->filtered($visible(), $params['filter'] ?? 'baru', $badRx, $recent)
            ->orderByRaw('status_changed_at is null')
            ->orderByDesc('status_changed_at')
            ->orderByRaw('case when status_code = ? then 1 else 0 end', [Onu::ONLINE])
            ->orderBy('id')
            ->paginate(self::PAGE_SIZE, ['*'], 'page', $params['page'] ?? 1);

        return response()->json([
            'configured' => $api->configured(),
            'synced_at' => $lastSync,
            // Pushed changes (Tahap 3): on when the webhook secret is set; last_at shows deliveries arrive.
            'webhook' => [
                'enabled' => filled(config('services.provolt.webhook_secret')),
                'last_at' => Setting::get(ProvoltWebhookController::LAST_WEBHOOK_KEY),
            ],
            'stale' => $lastSync === null || Carbon::parse($lastSync)->lt(now()->subMinutes(self::STALE_MINUTES)),
            // Only an error newer than the last success still matters.
            'error' => $error && (! $lastSync || ($lastAttempt && $lastAttempt > $lastSync)) ? $error : null,
            'thresholds' => [
                'bad_rx' => $badRx,
                'pon_outage' => (int) config('services.provolt.pon_outage'),
                'odp_outage' => (int) config('services.provolt.odp_outage'),
                'recent_hours' => (int) config('services.provolt.recent_hours'),
            ],
            'summary' => [
                'total' => (int) $byStatus->sum(),
                'online' => (int) ($byStatus[Onu::ONLINE] ?? 0),
                'los' => (int) ($byStatus[Onu::LOS] ?? 0),
                'dying_gasp' => (int) ($byStatus[Onu::DYING_GASP] ?? 0),
                'offline' => (int) ($byStatus[Onu::OFFLINE] ?? 0),
                'auth_failed' => (int) ($byStatus[Onu::AUTH_FAILED] ?? 0),
                'bad_rx' => $this->filtered($visible(), 'rx', $badRx, $recent)->count(),
                'matched' => $visible()->whereNotNull('customer_id')->count(),
                'problems' => $this->filtered($visible(), 'semua', $badRx, $recent)->count(),
                'recent' => $this->filtered($visible(), 'baru', $badRx, $recent)->count(),
            ],
            'pon_outages' => $this->ponOutages($visible, $recent),
            'odp_outages' => $this->odpOutages($visible, $recent),
            'problems' => $this->rows($problems->getCollection()),
            'page' => ['current' => $problems->currentPage(), 'last' => $problems->lastPage(), 'total' => $problems->total()],
            'results' => $q === '' ? null : $this->rows($this->search($visible(), $q)->limit(50)->get()),
            'olts' => $user->isAdministrator() ? $this->olts() : null,
        ]);
    }

    /**
     * Map layers of Monitoring mode, at every zoom level:
     *   - problems ("ONU bermasalah"): LOS, a weak signal, or anything that went down recently;
     *   - old ("ONU mati lama", only with old=1): Dying Gasp / Offline / Auth Failed for longer, mostly customers who left;
     * plus the ODPs where several customers went LOS recently. Polled every minute.
     */
    public function map(Request $request, ProvoltApi $api): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['area_id' => ['nullable', 'integer'], 'old' => ['nullable', 'boolean']]);
        $badRx = (float) config('services.provolt.bad_rx');
        $recent = now()->subHours((int) config('services.provolt.recent_hours'));
        $visible = fn () => Onu::query()->visibleTo($user)
            ->when($data['area_id'] ?? null, fn (Builder $q, $area) => $q->where('onus.area_id', $area));
        $located = fn (Builder $q) => $q->join('customers', 'customers.id', '=', 'onus.customer_id')->whereNotNull('customers.lat');

        $current = fn (Builder $w) => $w->where('onus.status_code', Onu::LOS)
            ->orWhere(fn (Builder $o) => $o->where('onus.status_code', Onu::ONLINE)->where('onus.rx_power', '<', $badRx))
            ->orWhere(fn (Builder $o) => $o->whereIn('onus.status_code', Onu::DOWN)->where('onus.status_changed_at', '>=', $recent));
        $old = fn (Builder $w) => $w->whereIn('onus.status_code', [Onu::DYING_GASP, Onu::OFFLINE, Onu::AUTH_FAILED])
            ->where(fn (Builder $o) => $o->whereNull('onus.status_changed_at')->orWhere('onus.status_changed_at', '<', $recent));

        $problems = $this->markers($located($visible())->where($current), $recent);
        $oldMarkers = ($data['old'] ?? false) ? $this->markers($located($visible())->where($old), $recent) : null;

        return response()->json([
            'configured' => $api->configured(),
            'synced_at' => Setting::get(NmsSync::LAST_SYNC_KEY),
            'bad_rx' => $badRx,
            'problems' => $problems,
            'truncated' => count($problems) >= self::MAP_LIMIT,
            'old' => $oldMarkers,
            'old_count' => $located($visible())->where($old)->count(),
            'old_truncated' => $oldMarkers !== null && count($oldMarkers) >= self::MAP_LIMIT,
            'odp_outages' => $this->odpOutages($visible, $recent),
        ]);
    }

    /** The ONUs of one problem filter: baru (down recently), semua, los, dying, offline, auth, rx (weak signal). */
    private function filtered(Builder $query, string $filter, float $badRx, Carbon $recent): Builder
    {
        return match ($filter) {
            'baru' => $query->whereIn('status_code', Onu::DOWN)->where('status_changed_at', '>=', $recent),
            'los' => $query->where('status_code', Onu::LOS),
            'dying' => $query->where('status_code', Onu::DYING_GASP),
            'offline' => $query->where('status_code', Onu::OFFLINE),
            'auth' => $query->where('status_code', Onu::AUTH_FAILED),
            'rx' => $query->where('status_code', Onu::ONLINE)->where('rx_power', '<', $badRx),
            default => $query->where(fn (Builder $w) => $w->whereIn('status_code', Onu::DOWN)
                ->orWhere(fn (Builder $o) => $o->where('status_code', Onu::ONLINE)->where('rx_power', '<', $badRx))),
        };
    }

    /** @return list<array<string, mixed>> */
    private function markers(Builder $query, Carbon $recent): array
    {
        return $query->limit(self::MAP_LIMIT)
            ->get(['onus.customer_id', 'customers.name', 'customers.customer_code', 'customers.lat', 'customers.lng', 'onus.status_code',
                'onus.rx_power', 'onus.status_changed_at'])
            ->map(fn ($r) => [
                'customer_id' => (int) $r->customer_id,
                'name' => $r->name,
                'customer_code' => $r->customer_code,
                'lat' => (float) $r->lat,
                'lng' => (float) $r->lng,
                'status_code' => (int) $r->status_code,
                'status' => Onu::statusLabel((int) $r->status_code),
                'rx_power' => $r->rx_power === null ? null : (float) $r->rx_power,
                'status_changed_at' => $r->status_changed_at ? Carbon::parse($r->status_changed_at)->toIso8601String() : null,
                'recent' => in_array((int) $r->status_code, Onu::DOWN, true) && $r->status_changed_at && Carbon::parse($r->status_changed_at)->gte($recent),
            ])
            ->values()
            ->all();
    }

    /** Reads one ONU straight from its OLT through the NMS ("Cek sekarang"). */
    public function refresh(Request $request, Onu $onu, ProvoltApi $api, NmsSync $sync): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->seesAllAreas() || $onu->area_id === null || $onu->area_id === $user->area_id, 403);

        try {
            $reading = $api->refresh($onu->nms_olt_id, $onu->pon_port, $onu->onu_number);
        } catch (ProvoltApiException $e) {
            return back()->with('noticeError', $e->getMessage());
        }

        if (! empty($reading['stale'])) {
            return back()->with('noticeError', 'OLT tidak menjawab, status ONU belum bisa dicek ulang. Coba lagi sebentar lagi.');
        }

        $sync->applyReading($onu, $reading, 'refresh');
        $rx = $onu->rx_power !== null ? ', Rx '.number_format($onu->rx_power, 1, ',', '.').' dBm' : '';

        return back()->with('notice', 'ONU '.($onu->customer?->name ?? $onu->name ?? $onu->serial_number)." sekarang {$onu->status}{$rx}.");
    }

    /** Maps a Provolt OLT to a FiberMap OLT (or unmaps it); the ONUs follow at the next sync. */
    public function mapOlt(Request $request, NmsOlt $nmsOlt): RedirectResponse
    {
        $data = $request->validate(['olt_id' => ['nullable', 'integer', 'exists:olts,id']]);

        DB::transaction(function () use ($nmsOlt, $data) {
            Olt::withoutGlobalScope('area')->where('provolt_olt_id', $nmsOlt->id)->get()
                ->each(fn (Olt $olt) => $olt->forceFill(['provolt_olt_id' => null])->save());

            if ($data['olt_id'] ?? null) {
                $olt = Olt::withoutGlobalScope('area')->findOrFail($data['olt_id']);
                $olt->forceFill(['provolt_olt_id' => $nmsOlt->id])->save();
                // Unmatched ONUs take the OLT's area straight away; matched ones keep their customer's.
                Onu::where('nms_olt_id', $nmsOlt->id)->whereNull('customer_id')->update(['area_id' => $olt->area_id]);
            }
        });

        return back()->with('notice', "OLT NMS {$nmsOlt->name} ".(($data['olt_id'] ?? null) ? 'dipetakan.' : 'dilepas dari OLT FiberMap.'));
    }

    /** PON ports where at least `pon_outage` ONUs went LOS recently: most likely a cut feeder or distribution cable. */
    private function ponOutages(callable $visible, Carbon $recent): array
    {
        $min = (int) config('services.provolt.pon_outage');
        $groups = $visible()->where('status_code', Onu::LOS)->where('status_changed_at', '>=', $recent)
            ->selectRaw('nms_olt_id, pon_port, count(*) as los, min(status_changed_at) as since')
            ->groupBy('nms_olt_id', 'pon_port')
            ->havingRaw('count(*) >= ?', [$min])
            ->orderByDesc('los')
            ->get();
        if ($groups->isEmpty()) {
            return [];
        }

        $totals = $visible()->whereIn('nms_olt_id', $groups->pluck('nms_olt_id')->unique())
            ->selectRaw('nms_olt_id, pon_port, count(*) as n')->groupBy('nms_olt_id', 'pon_port')->get()
            ->mapWithKeys(fn ($r) => ["{$r->nms_olt_id}|{$r->pon_port}" => (int) $r->n]);
        $olts = NmsOlt::with('olt:id,code,provolt_olt_id')->whereKey($groups->pluck('nms_olt_id')->unique())->get()->keyBy('id');

        return $groups->map(fn ($g) => [
            'nms_olt_id' => (int) $g->nms_olt_id,
            'olt' => $olts->get($g->nms_olt_id)?->olt?->code ?? $olts->get($g->nms_olt_id)?->name,
            'pon_port' => $g->pon_port,
            'los' => (int) $g->los,
            'total' => $totals["{$g->nms_olt_id}|{$g->pon_port}"] ?? (int) $g->los,
            'since' => $g->since ? Carbon::parse($g->since)->toIso8601String() : null,
        ])->values()->all();
    }

    /** ODPs where at least `odp_outage` customers' ONUs went LOS recently: most likely the ODP or the cable to it. */
    private function odpOutages(callable $visible, Carbon $recent): array
    {
        $min = (int) config('services.provolt.odp_outage');

        return $visible()->where('onus.status_code', Onu::LOS)->where('onus.status_changed_at', '>=', $recent)
            ->join('odp_ports', 'odp_ports.customer_id', '=', 'onus.customer_id')
            ->join('odps', 'odps.id', '=', 'odp_ports.odp_id')
            ->selectRaw('odps.id, odps.code, count(*) as los, min(onus.status_changed_at) as since')
            ->groupBy('odps.id', 'odps.code')
            ->havingRaw('count(*) >= ?', [$min])
            ->orderByDesc('los')
            ->get()
            ->map(fn ($r) => [
                'odp_id' => (int) $r->id,
                'code' => $r->code,
                'los' => (int) $r->los,
                'since' => $r->since ? Carbon::parse($r->since)->toIso8601String() : null,
            ])
            ->all();
    }

    private function search(Builder $query, string $q): Builder
    {
        $like = '%'.addcslashes($q, '\\%_').'%';
        $snLike = '%'.addcslashes(strtoupper((string) preg_replace('/[\s\-:.]+/', '', $q)), '\\%_').'%';

        return $query->where(fn (Builder $w) => $w->where('sn_key', 'like', $snLike)
            ->orWhere('serial_number', 'like', $like)
            ->orWhere('name', 'like', $like)
            ->orWhere('pppoe_username', 'like', $like)
            ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', $like)->orWhere('customer_code', 'like', $like)))
            ->orderBy('name');
    }

    private function rows(EloquentCollection $onus): array
    {
        return $onus->load([
            'nmsOlt:id,name',
            'nmsOlt.olt:id,code,provolt_olt_id',
            'customer:id,name,customer_code',
            'customer.port:id,odp_id,customer_id,number',
            'customer.port.odp' => fn ($q) => $q->withoutGlobalScope('area')->select('id', 'code'),
        ])->map(fn (Onu $o) => [
            'id' => $o->id,
            'olt' => $o->nmsOlt?->olt?->code ?? $o->nmsOlt?->name,
            'pon_port' => $o->pon_port,
            'onu_number' => $o->onu_number,
            'serial_number' => $o->serial_number,
            'name' => $o->name,
            'status' => $o->status,
            'status_code' => $o->status_code,
            'rx_power' => $o->rx_power,
            'tx_power' => $o->tx_power,
            'status_changed_at' => $o->status_changed_at?->toIso8601String(),
            'matched_by' => $o->matched_by,
            'customer' => $o->customer ? ['id' => $o->customer->id, 'name' => $o->customer->name, 'code' => $o->customer->customer_code] : null,
            'odp' => $o->customer?->port?->odp ? ['id' => $o->customer->port->odp->id, 'code' => $o->customer->port->odp->code, 'port' => $o->customer->port->number] : null,
        ])->all();
    }

    /** Provolt's OLTs with the FiberMap OLT each is mapped to, and the FiberMap OLTs to choose from. */
    private function olts(): array
    {
        return [
            'nms' => NmsOlt::with('olt:id,code,provolt_olt_id')->withCount('onus')->orderBy('name')->get()->map(fn (NmsOlt $o) => [
                'id' => $o->id,
                'name' => $o->name,
                'model' => $o->model,
                'online' => $o->online,
                'watcher' => $o->watcher,
                'onu_count' => $o->onus_count,
                'olt_id' => $o->olt?->id,
            ])->all(),
            'fibermap' => Olt::withoutGlobalScope('area')->with('area:id,code')->orderBy('code')->get(['id', 'code', 'area_id'])
                ->map(fn (Olt $o) => ['id' => $o->id, 'code' => $o->code, 'area' => $o->area?->code])->all(),
        ];
    }
}
