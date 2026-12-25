<?php

namespace App\Services;

use App\Exceptions\ProvoltApiException;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\NmsOlt;
use App\Models\Olt;
use App\Models\Onu;
use App\Models\OnuEvent;
use App\Models\Setting;
use App\Models\TicketingDevice;
use App\Support\OntSerial;
use App\Support\PersonName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies the ONU list of the Provolt NMS into `onus` (every two minutes), records changes between stable statuses
 * in `onu_events`, and finds the FiberMap customer of each ONU:
 *   1. sn: the customer's ONT SN in FiberMap,
 *   2. perangkat: the SN Ticketing records at the customer (ticketing_devices, customer_code = Ticketing id),
 *   3. nama: a customer named "1/1/5:13 Name" on the FiberMap OLT mapped to the ONU's OLT; its empty ONT SN is filled.
 *   4. tiket: after the pull, an ONU still without a customer whose name matches exactly one Ticketing customer with a
 *      location (and no other ONU carries that name) becomes a FiberMap customer, without an ODP port yet: code =
 *      Ticketing id, name/phone/address/location from Ticketing, ONT SN from the NMS. From then on it matches by SN.
 * ONUs that disappear from an OLT that was read in full are deleted with their events (unless the OLT returned none).
 */
class NmsSync
{
    public const LAST_SYNC_KEY = 'nms.last_sync_at';

    public const LAST_ERROR_KEY = 'nms.last_error';

    public const LAST_ATTEMPT_KEY = 'nms.last_attempt_at';

    /** "1/1/5:13 Name": PON port 1/1/5, ONU 13. */
    private const NAME_KEY = '/^\s*(\d+\/\d+\/\d+)\s*:\s*(\d+)\b/';

    private array $bySerial = [];

    private array $byDevice = [];

    private array $byName = [];

    /** @var array<int, int> nms_olt_id => FiberMap OLT id */
    private array $oltOf = [];

    /** @var array<int, ?int> nms_olt_id => area of the mapped FiberMap OLT */
    private array $oltArea = [];

    public function __construct(private ProvoltApi $api) {}

    public function configured(): bool
    {
        return $this->api->configured();
    }

    /**
     * One full pull. Returns counts; a failure is kept in settings (shown on the Monitoring page) and returned as `error`.
     *
     * @return array{olts: int, onus: int, events: int, matched: int, serials_filled: int, customers_added: int, error: ?string}
     */
    public function run(): array
    {
        $result = ['olts' => 0, 'onus' => 0, 'events' => 0, 'matched' => 0, 'serials_filled' => 0, 'customers_added' => 0, 'error' => null];
        $started = now();
        Setting::put(self::LAST_ATTEMPT_KEY, $started->toIso8601String());

        try {
            $olts = $this->storeOlts($this->api->olts());
            $result['olts'] = count($olts);
            $this->loadMatchers();

            foreach ($olts as $oltId) {
                $counts = $this->syncOlt($oltId, $started);
                foreach ($counts as $key => $n) {
                    $result[$key] += $n;
                }
            }
            [$added, $linked] = $this->addTicketingCustomers($started);
            $result['customers_added'] = $added;
            $result['matched'] += $added + $linked;

            Setting::put(self::LAST_SYNC_KEY, $started->toIso8601String());
            // Webhook delivery ids only matter while Provolt may still retry them.
            DB::table('nms_webhook_deliveries')->where('received_at', '<', now()->subWeek())->delete();
            Setting::put(self::LAST_ERROR_KEY, null);
        } catch (ProvoltApiException $e) {
            $result['error'] = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $result['error'] = 'Sinkron NMS gagal: '.$e->getMessage();
        }

        if ($result['error']) {
            Setting::put(self::LAST_ERROR_KEY, $result['error']);
        }

        return $result;
    }

    /**
     * Applies one ONU reading from Provolt (a refresh, or a webhook event) to its row; records an event when its stable
     * status changed. Signal values are only touched when the reading carries them.
     */
    public function applyReading(Onu $onu, array $reading, string $source, ?Carbon $at = null): void
    {
        $code = $this->int($reading['status_code'] ?? null) ?? 0;
        $now = $at ?? now();

        $onu->status_code = $code;
        $onu->status = Onu::statusLabel($code);
        if (array_key_exists('rx_power', $reading)) {
            $onu->rx_power = $this->power($reading['rx_power']);
        }
        if (array_key_exists('tx_power', $reading)) {
            $onu->tx_power = $this->power($reading['tx_power']);
        }
        if (is_string($reading['pppoe_username'] ?? null) && $reading['pppoe_username'] !== '') {
            $onu->pppoe_username = mb_substr($reading['pppoe_username'], 0, 100);
        }

        if (Onu::isStable($code) && $onu->stable_code !== $code) {
            if ($onu->stable_code !== null) {
                $onu->moveStatus($onu->stable_code, $code, $now);
                OnuEvent::create([
                    'onu_id' => $onu->id, 'from_code' => $onu->stable_code, 'to_code' => $code,
                    'rx_power' => $onu->rx_power, 'source' => $source, 'detected_at' => $now,
                ]);
            }
            $onu->stable_code = $code;
        }

        $onu->save();
    }

    /**
     * Applies the status changes of a webhook delivery (`onu.status_changed`). An ONU the copy does not have yet is
     * left to the next sync; a change older than what the copy already knows (a late retry) is skipped.
     * Returns how many ONUs were updated.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function applyEvents(array $events): int
    {
        $applied = 0;
        foreach ($events as $event) {
            $olt = $this->int($event['olt_id'] ?? null);
            $number = $this->int($event['onu_id'] ?? null);
            $pon = is_string($event['pon_port'] ?? null) ? preg_replace('/^gpon-olt_/', '', trim($event['pon_port'])) : '';
            $code = $this->int(is_array($event['to'] ?? null) ? ($event['to']['status_code'] ?? null) : null);
            if ($olt === null || $number === null || $pon === '' || $code === null) {
                continue;
            }

            $onu = Onu::where('nms_olt_id', $olt)->where('pon_port', $pon)->where('onu_number', $number)->first();
            $at = $this->time($event['detected_at'] ?? null) ?? now();
            if (! $onu || ($onu->status_changed_at && $at->lt($onu->status_changed_at))) {
                continue;
            }

            // Provolt's rx_power comes from its cache and is stale once the ONU is down: only kept for Online.
            $reading = ['status_code' => $code, 'rx_power' => $code === Onu::ONLINE ? ($event['rx_power'] ?? null) : null];
            if (is_string($event['pppoe_username'] ?? null)) {
                $reading['pppoe_username'] = $event['pppoe_username'];
            }
            $this->applyReading($onu, $reading, 'webhook', $at);
            $applied++;
        }

        return $applied;
    }

    /**
     * Keeps Provolt's OLT list; returns the ids of the OLTs to read.
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<int>
     */
    private function storeOlts(array $records): array
    {
        $ids = [];
        foreach ($records as $record) {
            $id = $this->int($record['id'] ?? null);
            if ($id === null) {
                continue;
            }
            NmsOlt::updateOrCreate(['id' => $id], [
                'name' => mb_substr(is_string($record['name'] ?? null) && $record['name'] !== '' ? $record['name'] : "OLT {$id}", 0, 255),
                'model' => is_string($record['model'] ?? null) ? mb_substr($record['model'], 0, 50) : null,
                'online' => (bool) ($record['online'] ?? false),
                'onu_count' => $this->int($record['onu_count'] ?? null) ?? 0,
                'watcher' => is_string($record['watcher'] ?? null) ? mb_substr($record['watcher'], 0, 20) : null,
                'synced_at' => now(),
            ]);
            $ids[] = $id;
        }

        return $ids;
    }

    /** Loads what ONUs are matched against: SNs in FiberMap and Ticketing, "port:onu" names, mapped OLTs. */
    private function loadMatchers(): void
    {
        $this->bySerial = $this->byDevice = $this->byName = [];

        $customers = Customer::withoutGlobalScope('area')
            ->leftJoin('odp_ports', 'odp_ports.customer_id', '=', 'customers.id')
            ->leftJoin('odps', 'odps.id', '=', 'odp_ports.odp_id')
            ->leftJoin('odcs', 'odcs.id', '=', 'odps.odc_id')
            ->leftJoin('olt_ports', 'olt_ports.id', '=', 'odcs.olt_port_id')
            ->get(['customers.id', 'customers.area_id', 'customers.customer_code', 'customers.name', 'customers.ont_sn', 'olt_ports.olt_id']);

        $byCode = [];
        $duplicate = [];
        foreach ($customers as $c) {
            $ref = ['id' => $c->id, 'area_id' => $c->area_id];
            if ($key = OntSerial::key($c->ont_sn)) {
                // An SN typed on two customers matches neither.
                isset($this->bySerial[$key]) ? $duplicate[$key] = true : $this->bySerial[$key] = $ref;
            }
            if (filled($c->customer_code)) {
                $byCode[(string) $c->customer_code] = $ref;
            }
            if (preg_match(self::NAME_KEY, (string) $c->name, $m) && $c->olt_id) {
                $this->byName["{$c->olt_id}|{$m[1]}|{$m[2]}"] = [...$ref, 'empty_sn' => blank($c->ont_sn)];
            }
        }
        $this->bySerial = array_diff_key($this->bySerial, $duplicate);

        foreach (TicketingDevice::installed()->whereNotNull('ticketing_customer_id')->get(['sn_key', 'ticketing_customer_id']) as $d) {
            if (isset($byCode[$d->ticketing_customer_id])) {
                $this->byDevice[$d->sn_key] = $byCode[$d->ticketing_customer_id];
            }
        }

        $this->oltOf = $this->oltArea = [];
        foreach (Olt::withoutGlobalScope('area')->whereNotNull('provolt_olt_id')->get(['id', 'area_id', 'provolt_olt_id']) as $olt) {
            $this->oltOf[$olt->provolt_olt_id] = $olt->id;
            $this->oltArea[$olt->provolt_olt_id] = $olt->area_id;
        }
    }

    /** @return array{onus: int, events: int, matched: int, serials_filled: int} */
    private function syncOlt(int $oltId, Carbon $started): array
    {
        $counts = ['onus' => 0, 'events' => 0, 'matched' => 0, 'serials_filled' => 0];

        $existing = Onu::where('nms_olt_id', $oltId)
            ->get(['id', 'pon_port', 'onu_number', 'stable_code', 'status_changed_at', 'previous_code', 'previous_changed_at'])
            // A base collection: Eloquent's only() would filter by model id, not by these "port|onu" keys.
            ->toBase()
            ->keyBy(fn (Onu $o) => "{$o->pon_port}|{$o->onu_number}");

        $rows = [];
        $events = [];
        $fills = [];
        foreach ($this->api->eachOnu($oltId) as $record) {
            $pon = is_string($record['pon_port'] ?? null) ? preg_replace('/^gpon-olt_/', '', trim($record['pon_port'])) : '';
            $number = $this->int($record['onu_id'] ?? null);
            if ($pon === '' || mb_strlen($pon) > 20 || $number === null) {
                continue;
            }

            $key = "{$pon}|{$number}";
            $code = $this->int($record['status_code'] ?? null) ?? 0;
            $serial = is_string($record['serial_number'] ?? null) && trim($record['serial_number']) !== '' ? mb_substr(trim($record['serial_number']), 0, 64) : null;
            $snKey = OntSerial::key($serial);
            $rx = $this->power($record['rx_power'] ?? null);

            [$customer, $by] = $this->match($oltId, $pon, $number, $snKey);
            if ($customer) {
                $counts['matched']++;
                if ($by === 'nama' && $customer['empty_sn'] && $serial) {
                    $fills[$customer['id']] = $serial;
                }
            }

            $old = $existing->get($key);
            $stable = $old?->stable_code;
            if (Onu::isStable($code) && $stable !== $code) {
                if ($old && $stable !== null) {
                    $old->moveStatus($stable, $code, $started);
                    $events[] = ['onu_id' => $old->id, 'from_code' => $stable, 'to_code' => $code, 'rx_power' => $rx];
                }
                $stable = $code;
            }

            $rows[$key] = [
                'nms_olt_id' => $oltId,
                'pon_port' => $pon,
                'onu_number' => $number,
                'serial_number' => $serial,
                'sn_key' => $snKey,
                'pppoe_username' => is_string($record['pppoe_username'] ?? null) && $record['pppoe_username'] !== '' ? mb_substr($record['pppoe_username'], 0, 100) : null,
                'name' => is_string($record['name'] ?? null) && trim($record['name']) !== '' ? mb_substr(trim($record['name']), 0, 255) : null,
                'status' => Onu::statusLabel($code),
                'status_code' => $code,
                'stable_code' => $stable,
                'status_changed_at' => $old?->status_changed_at,
                'previous_code' => $old?->previous_code,
                'previous_changed_at' => $old?->previous_changed_at,
                'rx_power' => $rx,
                'tx_power' => $this->power($record['tx_power'] ?? null),
                'customer_id' => $customer['id'] ?? null,
                'matched_by' => $by,
                'area_id' => $customer['area_id'] ?? $this->oltArea[$oltId] ?? null,
                'polled_at' => $this->time($record['updated_at'] ?? null),
                'created_at' => $started,
                'updated_at' => $started,
            ];
        }

        // The PPPoE name is only given by lookups and refreshes; an empty one in the list must not wipe it.
        $update = array_diff(array_keys(reset($rows) ?: []), ['nms_olt_id', 'pon_port', 'onu_number', 'pppoe_username', 'created_at']);

        DB::transaction(function () use ($rows, $update, $existing, $events, $started, $fills, &$counts) {
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                Onu::upsert($chunk, ['nms_olt_id', 'pon_port', 'onu_number'], $update);
            }

            // An OLT that returns nothing (Provolt's cache empty after a restart) keeps its ONUs.
            $gone = $rows === [] ? collect() : $existing->keys()->diff(array_keys($rows));
            if ($gone->isNotEmpty()) {
                Onu::whereKey($existing->only($gone->all())->pluck('id')->all())->delete();
            }

            OnuEvent::insert(array_map(fn ($e) => [...$e, 'source' => 'sinkron', 'detected_at' => $started, 'created_at' => $started, 'updated_at' => $started], $events));

            foreach ($fills as $customerId => $serial) {
                $customer = Customer::withoutGlobalScope('area')->find($customerId);
                if ($customer && blank($customer->ont_sn)) {
                    $customer->ont_sn = mb_substr($serial, 0, 50);
                    // The NMS is the source here; the sync result keeps the count.
                    ActivityLog::muted(fn () => $customer->save());
                    $counts['serials_filled']++;
                }
            }
        });

        $counts['onus'] = count($rows);
        $counts['events'] = count($events);

        return $counts;
    }

    /**
     * Step 4 (tiket): ONUs left without a customer are matched by name to Ticketing customers that have a location.
     * Both sides must be unambiguous: a name on two ONUs, or on two Ticketing customers, matches nothing. A Ticketing
     * customer already in FiberMap (same code) is linked, its empty ONT SN filled; any other becomes a new FiberMap
     * customer in the ONU's area, without an ODP port. ONUs with no SN are left alone, and one with no known
     * area (its OLT not mapped) is only linked to a customer that exists already.
     *
     * @return array{0: int, 1: int} customers added, ONUs linked to an existing customer
     */
    private function addTicketingCustomers(Carbon $now): array
    {
        $onus = Onu::whereNull('customer_id')->whereNotNull('sn_key')->whereNotNull('name')
            ->get(['id', 'name', 'serial_number', 'area_id']);
        if ($onus->isEmpty()) {
            return [0, 0];
        }

        $onuNames = Onu::whereNotNull('name')->pluck('name')->map(fn ($n) => PersonName::key($n))->filter()->countBy();
        $ticketing = [];
        $ticketingNames = [];
        foreach (DB::table('ticketing_customers')->get(['ticketing_id', 'name', 'phone', 'address', 'lat', 'lng']) as $t) {
            if ($key = PersonName::key($t->name)) {
                $ticketingNames[$key] = ($ticketingNames[$key] ?? 0) + 1;
                $ticketing[$key] = $t;
            }
        }

        $matches = [];
        foreach ($onus as $onu) {
            $key = PersonName::key($onu->name);
            $t = $key !== null ? ($ticketing[$key] ?? null) : null;
            if ($t && $ticketingNames[$key] === 1 && ($onuNames[$key] ?? 0) === 1 && $t->lat !== null && $t->lng !== null) {
                $matches[(string) $t->ticketing_id] = [$onu, $t];
            }
        }
        if ($matches === []) {
            return [0, 0];
        }

        $existing = Customer::withoutGlobalScope('area')->whereIn('customer_code', array_map('strval', array_keys($matches)))
            ->get(['id', 'area_id', 'customer_code', 'ont_sn'])->keyBy('customer_code');
        $taken = Onu::whereIn('customer_id', $existing->pluck('id'))->pluck('customer_id')->flip();

        $added = 0;
        $linked = 0;
        DB::transaction(function () use ($matches, $existing, $taken, $now, &$added, &$linked) {
            $new = [];
            foreach ($matches as $code => [$onu, $t]) {
                $customer = $existing->get($code);
                if ($customer) {
                    // Already in FiberMap and watched through another ONU: leave both as they are.
                    if (isset($taken[$customer->id])) {
                        continue;
                    }
                    if (blank($customer->ont_sn)) {
                        $customer->ont_sn = mb_substr((string) $onu->serial_number, 0, 50);
                        ActivityLog::muted(fn () => $customer->save());
                    }
                    Onu::whereKey($onu->id)->update(['customer_id' => $customer->id, 'matched_by' => 'tiket', 'area_id' => $customer->area_id]);
                    $linked++;

                    continue;
                }

                // A new customer needs an area: the ONU's, known once its OLT is mapped.
                if ($onu->area_id === null) {
                    continue;
                }
                $new[$code] = [
                    'area_id' => $onu->area_id,
                    'customer_code' => mb_substr((string) $code, 0, 50),
                    'name' => mb_substr((string) $t->name, 0, 255),
                    'phone' => $t->phone !== null ? mb_substr((string) $t->phone, 0, 30) : null,
                    'address' => $t->address !== null ? mb_substr((string) $t->address, 0, 255) : null,
                    'lat' => $t->lat,
                    'lng' => $t->lng,
                    'ont_sn' => mb_substr((string) $onu->serial_number, 0, 50),
                    'status' => 'aktif',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Written in bulk, without one activity entry each: the sync result keeps the count.
            foreach (array_chunk($new, 500, true) as $chunk) {
                Customer::insert(array_values($chunk));
                $ids = Customer::withoutGlobalScope('area')->whereIn('customer_code', array_keys($chunk))->pluck('id', 'customer_code');
                foreach ($chunk as $code => $row) {
                    if ($id = $ids[$code] ?? null) {
                        Onu::whereKey($matches[$code][0]->id)->update(['customer_id' => $id, 'matched_by' => 'tiket']);
                        $added++;
                    }
                }
            }
        });

        return [$added, $linked];
    }

    /**
     * @return array{0: ?array{id: int, area_id: ?int, empty_sn?: bool}, 1: ?string}
     */
    private function match(int $oltId, string $pon, int $number, ?string $snKey): array
    {
        if ($snKey !== null && isset($this->bySerial[$snKey])) {
            return [$this->bySerial[$snKey], 'sn'];
        }
        if ($snKey !== null && isset($this->byDevice[$snKey])) {
            return [$this->byDevice[$snKey], 'perangkat'];
        }
        $olt = $this->oltOf[$oltId] ?? null;
        if ($olt !== null && isset($this->byName["{$olt}|{$pon}|{$number}"])) {
            return [$this->byName["{$olt}|{$pon}|{$number}"], 'nama'];
        }

        return [null, null];
    }

    private function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /** Optical power in dBm; Provolt sends 0 or nothing when it has no reading. */
    private function power(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $value = round((float) $value, 2);

        return $value == 0.0 || $value < -60 || $value > 15 ? null : $value;
    }

    private function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
