<?php

namespace App\Services;

use App\Exceptions\TicketingApiException;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\TicketingCustomer;
use App\Models\TicketingSyncRun;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pulls customers from the Ticketing API into ticketing_customers, then brings linked FiberMap customers
 * (customer_code = Ticketing id) in line: name/phone/address from Ticketing, location only when FiberMap has none.
 * Network data, package, ONT SN, status and ports in FiberMap are never touched; nothing is deleted.
 */
class TicketingSync
{
    public const LAST_SYNC_KEY = 'ticketing.last_sync_at';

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
     * The last-sync moment only advances when every page was fetched.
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
        ]);

        $since = $full ? null : Carbon::parse($last)->subMinutes(self::OVERLAP_MINUTES)
            ->setTimezone(self::TICKETING_TZ)->format('Y-m-d\TH:i:s');

        try {
            foreach ($this->api->eachCustomer($since) as $record) {
                $run->fetched++;
                $this->store($record, $run);
            }
            $run->customers_updated = $this->applyToCustomers();
            Setting::put(self::LAST_SYNC_KEY, $run->started_at->toIso8601String());
        } catch (TicketingApiException $e) {
            $run->error = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $run->error = 'Sinkron gagal: '.$e->getMessage();
        }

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
