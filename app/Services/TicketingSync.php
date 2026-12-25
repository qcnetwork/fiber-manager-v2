<?php

namespace App\Services;

use App\Exceptions\TicketingApiException;
use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\Setting;
use App\Models\TicketingCustomer;
use App\Models\TicketingDevice;
use App\Models\TicketingSyncRun;
use App\Support\OntSerial;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pulls customers from the Ticketing API into ticketing_customers, then brings linked FiberMap customers
 * (customer_code = Ticketing id) in line: name/phone/address from Ticketing, location only when FiberMap has none.
 *
 * Then pulls the SN devices (modem / ONT) Ticketing records at customers into ticketing_devices, and fills the
 * ONT SN of linked FiberMap customers from them: only an empty one, or one Ticketing says was removed from that
 * customer (the modem was swapped). An SN typed in FiberMap that Ticketing does not know is never overwritten;
 * it is listed on the admin page instead. Network data, package, status and ports are never touched; nothing is deleted.
 *
 * Every Ticketing customer with a location that FiberMap does not have yet becomes a FiberMap customer (code =
 * Ticketing id), without an ODP port, in the area of the nearest ODP. Its ONT SN is filled later by the NMS sync
 * (name match) or from Ticketing's devices. Ticketing customers without a location are left out: they have no place
 * on the map and no area.
 */
class TicketingSync
{
    public const LAST_SYNC_KEY = 'ticketing.last_sync_at';

    public const LAST_DEVICE_SYNC_KEY = 'ticketing.last_device_sync_at';

    /** Ticketing works in local time; updated_since is sent in its zone, like its documentation's examples. */
    private const TICKETING_TZ = 'Asia/Jakarta';

    /** Each changed-only pull starts this far before the previous one, against clock differences. */
    private const OVERLAP_MINUTES = 5;

    public function __construct(private TicketingApi $api) {}

    public function configured(): bool
    {
        return $this->api->configured();
    }

    /**
     * Runs one sync; a failure is recorded on the returned run (error) instead of thrown.
     * Customers and devices each keep their own last-sync moment, which only advances when every page was fetched.
     */
    public function run(bool $full = false, ?int $userId = null): TicketingSyncRun
    {
        $last = Setting::get(self::LAST_SYNC_KEY);
        $full = $full || ! $last;

        $run = TicketingSyncRun::create([
            'user_id' => $userId,
            'mode' => $full ? TicketingSyncRun::MODE_FULL : TicketingSyncRun::MODE_CHANGED,
            'started_at' => now(),
            'fetched' => 0,
            'created' => 0,
            'changed' => 0,
            'customers_updated' => 0,
            'customers_added' => 0,
            'devices_fetched' => 0,
            'serials_filled' => 0,
        ]);

        $errors = [];

        $errors[] = $this->attempt(function () use ($run, $full, $last) {
            foreach ($this->api->eachCustomer($full ? null : $this->since($last)) as $record) {
                $run->fetched++;
                $this->store($record, $run);
            }
            $run->customers_updated = $this->applyToCustomers();
            $run->customers_added = $this->addMissingCustomers();
            Setting::put(self::LAST_SYNC_KEY, $run->started_at->toIso8601String());
        });

        $errors[] = $this->attempt(function () use ($run, $full) {
            $lastDevices = Setting::get(self::LAST_DEVICE_SYNC_KEY);
            foreach ($this->api->eachDevice($full || ! $lastDevices ? null : $this->since($lastDevices)) as $record) {
                $run->devices_fetched++;
                $this->storeDevice($record);
            }
            Setting::put(self::LAST_DEVICE_SYNC_KEY, $run->started_at->toIso8601String());
        }, 'SN perangkat: ');

        // Also after a failed device pull: customers may have been linked since the last run.
        $errors[] = $this->attempt(function () use ($run) {
            $run->serials_filled = $this->applySerials();
        }, 'SN perangkat: ');

        $run->error = implode(' · ', array_filter($errors)) ?: null;
        $run->finished_at = now();
        $run->save();

        return $run;
    }

    /** Brings every linked FiberMap customer in line with its Ticketing copy; returns how many changed. */
    public function applyToCustomers(): int
    {
        $updated = 0;

        Customer::withoutGlobalScope('area')
            ->whereIn('customer_code', TicketingCustomer::select('ticketing_id'))
            ->with('ticketing')
            ->chunkById(200, function ($customers) use (&$updated) {
                foreach ($customers as $customer) {
                    if ($customer->ticketing && $this->applyTo($customer, $customer->ticketing)) {
                        $updated++;
                    }
                }
            });

        return $updated;
    }

    /**
     * Creates the FiberMap customers that only Ticketing has (those with a location), in the area of the nearest
     * ODP (or, with no ODP yet, the nearest area centre). Written in bulk without activity entries; returns how many.
     */
    public function addMissingCustomers(): int
    {
        $places = Odp::withoutGlobalScope('area')->whereNotNull('lat')->get(['area_id', 'lat', 'lng'])
            ->map(fn ($o) => [(float) $o->lat, (float) $o->lng, (int) $o->area_id])->all();
        if ($places === []) {
            $places = Area::whereNotNull('center_lat')->whereNotNull('center_lng')->get(['id', 'center_lat', 'center_lng'])
                ->map(fn ($a) => [(float) $a->center_lat, (float) $a->center_lng, (int) $a->id])->all();
        }
        if ($places === []) {
            return 0;
        }

        $added = 0;
        TicketingCustomer::whereNotNull('lat')->whereNotNull('lng')
            ->whereNotIn('ticketing_id', Customer::withoutGlobalScope('area')->whereNotNull('customer_code')->select('customer_code'))
            ->chunkById(500, function ($chunk) use ($places, &$added) {
                $now = now();
                $rows = $chunk->map(fn (TicketingCustomer $t) => [
                    ...$t->masterValues(),
                    'area_id' => $this->nearestArea($places, (float) $t->lat, (float) $t->lng),
                    'customer_code' => mb_substr($t->ticketing_id, 0, 50),
                    'lat' => $t->lat,
                    'lng' => $t->lng,
                    'status' => 'aktif',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                Customer::insert($rows);
                $added += count($rows);
            });

        return $added;
    }

    /** @param  list<array{0: float, 1: float, 2: int}>  $places  lat, lng, area */
    private function nearestArea(array $places, float $lat, float $lng): int
    {
        $best = null;
        $bestDistance = INF;
        $scale = cos(deg2rad($lat)) ** 2;
        foreach ($places as [$pLat, $pLng, $area]) {
            $distance = ($pLat - $lat) ** 2 + ($pLng - $lng) ** 2 * $scale;
            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$area, $distance];
            }
        }

        return $best;
    }

    /** Applies one Ticketing copy to a FiberMap customer; true when something changed. */
    public function applyTo(Customer $customer, TicketingCustomer $ticketing): bool
    {
        $customer->fill($ticketing->masterValues());
        if (($customer->lat === null || $customer->lng === null) && $ticketing->lat !== null && $ticketing->lng !== null) {
            $customer->lat = $ticketing->lat;
            $customer->lng = $ticketing->lng;
        }

        if (! $customer->isDirty()) {
            return false;
        }

        // Ticketing is the author of these changes; the sync run keeps the count.
        ActivityLog::muted(fn () => $customer->save());

        return true;
    }

    /** Fills the ONT SN of every FiberMap customer that has a device in Ticketing; returns how many changed. */
    public function applySerials(): int
    {
        $filled = 0;

        Customer::withoutGlobalScope('area')
            ->whereIn('customer_code', TicketingDevice::select('ticketing_customer_id'))
            ->chunkById(200, function ($customers) use (&$filled) {
                foreach ($customers as $customer) {
                    if ($this->applySerialTo($customer)) {
                        $filled++;
                    }
                }
            });

        return $filled;
    }

    /**
     * Sets a customer's ONT SN from Ticketing when it has exactly one installed device and the SN in FiberMap is
     * empty or one Ticketing says was removed from this customer. Saved without its own log line, like applyTo().
     */
    public function applySerialTo(Customer $customer): bool
    {
        $serial = $this->serialFor($customer);
        if ($serial === null) {
            return false;
        }

        $customer->ont_sn = mb_substr($serial, 0, 50);
        ActivityLog::muted(fn () => $customer->save());

        return true;
    }

    /** The SN Ticketing would put on this customer, or null when it would leave the customer as it is. */
    public function serialFor(Customer $customer): ?string
    {
        if (blank($customer->customer_code)) {
            return null;
        }

        $devices = TicketingDevice::where('ticketing_customer_id', (string) $customer->customer_code)->get();
        $installed = $devices->where('is_installed', true);
        if ($installed->count() !== 1) {
            return null;
        }

        $device = $installed->first();
        $current = OntSerial::key($customer->ont_sn);
        if ($current === $device->sn_key) {
            return null;
        }

        $swapped = $current !== null && $devices->where('is_installed', false)->contains('sn_key', $current);

        return $current === null || $swapped ? $device->serial_number : null;
    }

    /** Runs one part of the sync; returns its error message instead of throwing. */
    private function attempt(callable $part, string $prefix = ''): ?string
    {
        try {
            $part();

            return null;
        } catch (TicketingApiException $e) {
            return $prefix.$e->getMessage();
        } catch (Throwable $e) {
            report($e);

            return $prefix.'Sinkron gagal: '.$e->getMessage();
        }
    }

    /** updated_since for a changed-only pull after the given last-sync moment. */
    private function since(string $last): string
    {
        return Carbon::parse($last)->subMinutes(self::OVERLAP_MINUTES)->setTimezone(self::TICKETING_TZ)->format('Y-m-d\TH:i:s');
    }

    /** Saves one API record into ticketing_customers; malformed records are skipped. */
    private function store(array $record, TicketingSyncRun $run): void
    {
        $id = $record['id'] ?? null;
        $name = $record['name'] ?? null;
        if (! (is_string($id) || is_int($id)) || trim((string) $id) === '' || ! is_string($name) || trim($name) === '') {
            return;
        }

        [$lat, $lng] = $this->coordinates($record['latitude'] ?? null, $record['longitude'] ?? null);

        $copy = TicketingCustomer::firstOrNew(['ticketing_id' => mb_substr(trim((string) $id), 0, 50)]);
        $copy->fill([
            'name' => mb_substr(trim($name), 0, 255),
            'phone' => $this->text($record['phone'] ?? null, 30),
            'address' => $this->text($record['address'] ?? null, 255),
            'lat' => $lat,
            'lng' => $lng,
            'network' => is_array($record['network'] ?? null) ? $record['network'] : null,
            'remote_updated_at' => $this->time($record['updated_at'] ?? null),
        ]);

        if (! $copy->exists) {
            $run->created++;
        } elseif ($copy->isDirty()) {
            $run->changed++;
        }

        $copy->synced_at = now();
        $copy->save();
    }

    /** Saves one device record into ticketing_devices, keyed by its SN; malformed records are skipped. */
    private function storeDevice(array $record): void
    {
        $serial = $this->text($record['serial_number'] ?? null, 100);
        $key = OntSerial::key($serial);
        if ($key === null) {
            return;
        }

        $customer = is_array($record['customer'] ?? null) ? $record['customer'] : [];
        $item = is_array($record['item'] ?? null) ? $record['item'] : [];
        $installed = $record['is_installed'] ?? true;

        $device = TicketingDevice::firstOrNew(['sn_key' => $key]);
        $device->fill([
            'serial_number' => $serial,
            'mac' => $this->text($record['mac'] ?? null, 30),
            'item_code' => $this->text($item['code'] ?? null, 50),
            'item_name' => $this->text($item['name'] ?? null, 255),
            'ticketing_customer_id' => $this->text($customer['id'] ?? null, 50),
            'is_installed' => is_bool($installed) ? $installed : (bool) $installed,
            'installed_at' => $this->time($record['installed_at'] ?? null),
            'technician' => $this->text($record['technician'] ?? null, 255),
            'ticket_number' => $this->text($record['ticket_number'] ?? null, 30),
            'removed_at' => $this->time($record['removed_at'] ?? null),
            'removed_reason' => $this->text($record['removed_reason'] ?? null, 255),
            'remote_updated_at' => $this->time($record['updated_at'] ?? null),
            'synced_at' => now(),
        ]);
        $device->save();
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** @return array{0: ?float, 1: ?float} */
    private function coordinates(mixed $lat, mixed $lng): array
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return [null, null];
        }
        $lat = round((float) $lat, 7);
        $lng = round((float) $lng, 7);

        return abs($lat) <= 90 && abs($lng) <= 180 && ($lat != 0.0 || $lng != 0.0) ? [$lat, $lng] : [null, null];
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
