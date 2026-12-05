<?php

namespace App\Services;

use App\Exceptions\TicketingApiException;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\TicketingCustomer;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tickets and gamas still in progress in Ticketing, for the "Tiket berjalan" map layer.
 * Read live from the API at most once a minute (cached), never stored in the database.
 * FiberMap stays the reference for location and network: a ticket of a linked customer is placed at the
 * customer's FiberMap point and shows its FiberMap ODP/port.
 */
class LiveTickets
{
    public const CACHE_KEY = 'ticketing.live';

    /** Last successful snapshot, served (marked stale) while Ticketing is unreachable. */
    public const LAST_KEY = 'ticketing.live.last';

    public const TTL_SECONDS = 60;

    /** After a failure, wait this long before asking Ticketing again. */
    public const RETRY_SECONDS = 30;

    /** An ODP with at least this many open gangguan tickets is flagged on the map. */
    public const ODP_ALERT_MIN = 2;

    /** Who handles the ticket now, by Ticketing status. Unknown statuses become 'lain'. */
    public const STAGES = [
        'PROSES_CS' => 'cs',
        'MENUNGGU_KONFIRMASI' => 'cs',
        'PSB_CEK_LOKASI' => 'cs',
        'PSB_KONFIRMASI' => 'cs',
        'ANTRIAN_HELPDESK' => 'noc',
        'HELPDESK_CEK' => 'noc',
        'CEK_ULANG' => 'noc',
        'ANTRIAN_TEKNISI' => 'teknisi',
        'PERBAIKAN' => 'teknisi',
        'PSB_ANTRIAN_SURVEY' => 'teknisi',
        'PSB_SURVEY' => 'teknisi',
        'PSB_ANTRIAN_PASANG' => 'teknisi',
        'PSB_PEMASANGAN' => 'teknisi',
        'GAMAS' => 'gamas',
        'PENDING' => 'pending',
    ];

    /**
     * Statuses in which a set repair_started_at means the crew is on site now: Ticketing sets it when a technician
     * presses "Mulai Perbaikan" ("telah tiba di lokasi") and clears it when a new repair round is assigned.
     */
    public const ON_SITE_STATUSES = ['PERBAIKAN', 'PSB_SURVEY', 'PSB_PEMASANGAN'];

    public function __construct(private TicketingApi $api) {}

    public function configured(): bool
    {
        return $this->api->configured();
    }

    /**
     * Open tickets and gamas as seen by one user: placed, linked to FiberMap and limited to their area.
     *
     * @return array{configured: bool, fetched_at: ?string, stale: bool, error: ?string, tickets: list<array<string, mixed>>, incidents: list<array<string, mixed>>, odp_alerts: list<array<string, mixed>>}
     */
    public function forUser(User $user): array
    {
        if (! $this->configured()) {
            return ['configured' => false, 'fetched_at' => null, 'stale' => false, 'error' => null, 'tickets' => [], 'incidents' => [], 'odp_alerts' => []];
        }

        $snapshot = $this->snapshot();
        $tickets = $this->link($snapshot['tickets']);

        if (! $user->seesAllAreas()) {
            // Tickets whose area cannot be told stay visible: better shown twice than an outage hidden.
            $tickets = array_values(array_filter($tickets, fn ($t) => $t['area_id'] === null || $t['area_id'] === $user->area_id));
        }

        return [
            'configured' => true,
            'fetched_at' => $snapshot['fetched_at'],
            'stale' => $snapshot['stale'],
            'error' => $snapshot['error'],
            'tickets' => $tickets,
            'incidents' => $this->placeIncidents($snapshot['incidents'], $tickets, $user->seesAllAreas()),
            'odp_alerts' => $this->odpAlerts($tickets),
        ];
    }

    /**
     * The normalised API data, from cache when younger than a minute.
     *
     * @return array{fetched_at: ?string, stale: bool, error: ?string, tickets: list<array<string, mixed>>, incidents: list<array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $snapshot = [
                'fetched_at' => now()->toIso8601String(),
                'stale' => false,
                'error' => null,
                'tickets' => array_values(array_filter(array_map($this->ticket(...), $this->api->openTickets()))),
                'incidents' => array_values(array_filter(array_map($this->incident(...), $this->api->openIncidents()))),
            ];
            Cache::put(self::CACHE_KEY, $snapshot, self::TTL_SECONDS);
            Cache::forever(self::LAST_KEY, $snapshot);

            return $snapshot;
        } catch (TicketingApiException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $error = 'Gagal mengambil tiket dari Ticketing.';
        }

        $last = Cache::get(self::LAST_KEY);
        $snapshot = [
            ...(is_array($last) ? $last : ['fetched_at' => null, 'tickets' => [], 'incidents' => []]),
            'stale' => true,
            'error' => $error,
        ];
        Cache::put(self::CACHE_KEY, $snapshot, self::RETRY_SECONDS);

        return $snapshot;
    }

    public static function stage(string $status): string
    {
        return self::STAGES[$status] ?? 'lain';
    }

    /** One API ticket reduced to what the map shows; null when it has no number. */
    private function ticket(array $r): ?array
    {
        $number = $this->text($r['number'] ?? null);
        if ($number === null) {
            return null;
        }

        $status = $this->text($r['status'] ?? null) ?? '';
        $customer = is_array($r['customer'] ?? null) ? $r['customer'] : [];
        $installation = is_array($r['installation'] ?? null) ? $r['installation'] : [];
        [$lat, $lng] = $this->coordinates($customer['latitude'] ?? null, $customer['longitude'] ?? null);
        $repairStarted = $this->text($r['repair_started_at'] ?? null);
        $onSite = $repairStarted !== null && in_array($status, self::ON_SITE_STATUSES, true);

        return [
            'number' => $number,
            'kind' => ($this->text($r['kind'] ?? null) ?? '') === 'PSB' ? 'PSB' : 'GANGGUAN',
            'status' => $status,
            'status_label' => $this->text($r['status_label'] ?? null) ?? $status,
            'stage' => self::stage($status),
            'queued' => str_contains($status, 'ANTRIAN'),
            'on_site' => $onSite,
            'on_site_since' => $onSite ? $repairStarted : null,
            'priority' => $this->text($r['priority'] ?? null),
            'category' => $this->text($r['category'] ?? null),
            'complaint' => mb_strimwidth($this->text($r['complaint'] ?? null) ?? '', 0, 300, '…') ?: null,
            'incident' => $this->text($r['incident'] ?? null),
            'helpdesk' => $this->text($r['helpdesk'] ?? null),
            'technicians' => array_values(array_filter(array_map($this->text(...), is_array($r['technicians'] ?? null) ? $r['technicians'] : []))),
            'customer_code' => $this->text($customer['id'] ?? null),
            'customer_name' => $this->text($customer['name'] ?? null),
            'address' => $this->text($customer['address'] ?? null),
            'lat' => $lat,
            'lng' => $lng,
            'ticketing_odp' => $this->text($installation['odp'] ?? null),
            'created_at' => $this->text($r['created_at'] ?? null),
            'updated_at' => $this->text($r['updated_at'] ?? null),
        ];
    }

    private function incident(array $r): ?array
    {
        $number = $this->text($r['number'] ?? null);
        if ($number === null) {
            return null;
        }
        $status = $this->text($r['status'] ?? null) ?? '';
        $repairStarted = $this->text($r['repair_started_at'] ?? null);
        $onSite = $repairStarted !== null && $status === 'PERBAIKAN';

        return [
            'number' => $number,
            'title' => $this->text($r['title'] ?? null) ?? $number,
            'area' => $this->text($r['area'] ?? null),
            'cause' => $this->text($r['cause'] ?? null),
            'status' => $status,
            'status_label' => $this->text($r['status_label'] ?? null) ?? $status,
            'on_site' => $onSite,
            'on_site_since' => $onSite ? $repairStarted : null,
            'ticket_count' => is_numeric($r['ticket_count'] ?? null) ? (int) $r['ticket_count'] : 0,
            'technicians' => array_values(array_filter(array_map($this->text(...), is_array($r['technicians'] ?? null) ? $r['technicians'] : []))),
            'estimated_resolved_at' => $this->text($r['estimated_resolved_at'] ?? null),
            'created_at' => $this->text($r['created_at'] ?? null),
        ];
    }

    /**
     * Adds the FiberMap side: linked customer (its point, ODP, port, area), otherwise an ODP found by code.
     *
     * @param  list<array<string, mixed>>  $tickets
     * @return list<array<string, mixed>>
     */
    private function link(array $tickets): array
    {
        $codes = array_values(array_unique(array_filter(array_column($tickets, 'customer_code'))));

        $customers = Customer::withoutGlobalScope('area')
            ->with(['port' => fn ($q) => $q->select('id', 'odp_id', 'number', 'customer_id'), 'port.odp' => fn ($q) => $q->withoutGlobalScope('area')->select('id', 'code', 'area_id')])
            ->whereIn('customer_code', $codes)
            ->get(['id', 'customer_code', 'area_id', 'lat', 'lng'])
            ->keyBy('customer_code');

        // Unlinked tickets: the ODP Ticketing names (PSB installation, or the synced customer copy).
        $networkOdp = TicketingCustomer::whereIn('ticketing_id', $codes)->pluck('network', 'ticketing_id')
            ->map(fn ($n) => is_array($n) && is_string($n['odp'] ?? null) ? $n['odp'] : null);
        $odpCodes = [];
        foreach ($tickets as $t) {
            $odpCodes[] = $t['ticketing_odp'] ?? $networkOdp[$t['customer_code']] ?? null;
        }
        $odps = Odp::withoutGlobalScope('area')->whereIn('code', array_filter(array_unique($odpCodes)))
            ->get(['id', 'code', 'area_id'])->keyBy('code');

        foreach ($tickets as $i => &$t) {
            $customer = $t['customer_code'] !== null ? $customers->get($t['customer_code']) : null;
            $odp = $customer?->port?->odp ?? ($odpCodes[$i] !== null ? $odps->get($odpCodes[$i]) : null);

            if ($customer?->lat !== null && $customer->lng !== null) {
                [$t['lat'], $t['lng']] = [(float) $customer->lat, (float) $customer->lng];
            }
            $t['customer_id'] = $customer?->id;
            $t['odp_id'] = $odp?->id;
            $t['odp'] = $odp?->code;
            $t['port'] = $customer?->port?->number;
            $t['area_id'] = $customer?->area_id ?? $odp?->area_id;
        }
        unset($t);

        return $tickets;
    }

    /**
     * Gamas, each placed at the middle of its located tickets. A user limited to one area only sees gamas
     * with a ticket they can see.
     *
     * @param  list<array<string, mixed>>  $incidents
     * @param  list<array<string, mixed>>  $tickets  already limited to the user's area
     * @return list<array<string, mixed>>
     */
    private function placeIncidents(array $incidents, array $tickets, bool $allAreas): array
    {
        $byIncident = [];
        foreach ($tickets as $t) {
            if ($t['incident'] !== null) {
                $byIncident[$t['incident']][] = $t;
            }
        }

        $placed = [];
        foreach ($incidents as $incident) {
            $own = $byIncident[$incident['number']] ?? [];
            if (! $allAreas && $own === []) {
                continue;
            }
            $located = array_filter($own, fn ($t) => $t['lat'] !== null);
            $placed[] = [
                ...$incident,
                'tickets' => array_column($own, 'number'),
                'lat' => $located ? round(array_sum(array_column($located, 'lat')) / count($located), 7) : null,
                'lng' => $located ? round(array_sum(array_column($located, 'lng')) / count($located), 7) : null,
            ];
        }

        return $placed;
    }

    /** @param list<array<string, mixed>> $tickets */
    private function odpAlerts(array $tickets): array
    {
        $counts = [];
        foreach ($tickets as $t) {
            if ($t['kind'] === 'GANGGUAN' && $t['odp_id'] !== null) {
                $counts[$t['odp_id']] ??= ['odp_id' => $t['odp_id'], 'code' => $t['odp'], 'count' => 0];
                $counts[$t['odp_id']]['count']++;
            }
        }

        return array_values(array_filter($counts, fn ($c) => $c['count'] >= self::ODP_ALERT_MIN));
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @return array{0: ?float, 1: ?float} */
    private function coordinates(mixed $lat, mixed $lng): array
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return [null, null];
        }
        [$lat, $lng] = [(float) $lat, (float) $lng];
        if (abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return [null, null];
        }

        return [$lat, $lng];
    }
}
