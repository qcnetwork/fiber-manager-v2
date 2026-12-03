<?php

namespace App\Models;

use Database\Factories\TicketingCustomerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * Local copy of a customer from the Ticketing app, which is the master of name, phone and address.
 * A FiberMap customer is linked to it when its customer_code equals ticketing_id (always compared as strings).
 */
class TicketingCustomer extends Model
{
    /** @use HasFactory<TicketingCustomerFactory> */
    use HasFactory;

    /** Fields Ticketing owns; locked in FiberMap for linked customers. */
    public const MASTER_FIELDS = ['name', 'phone', 'address'];

    protected $fillable = [
        'ticketing_id', 'name', 'phone', 'address', 'lat', 'lng', 'network', 'remote_updated_at', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'network' => 'array',
            'remote_updated_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /** The linked FiberMap customer (subject to the user's area scope). */
    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class, 'customer_code', 'ticketing_id');
    }

    /** Not linked to any FiberMap customer, in any area. */
    public function scopeUnlinked(Builder $query): void
    {
        $query->whereNotIn('ticketing_id', DB::table('customers')->whereNotNull('customer_code')->select('customer_code'));
    }

    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);
        if ($term === '') {
            return;
        }
        $like = '%'.addcslashes($term, '\\%_').'%';
        $query->where(fn (Builder $q) => $q
            ->where('ticketing_id', 'like', $like)
            ->orWhere('name', 'like', $like)
            ->orWhere('phone', 'like', $like)
            ->orWhere('address', 'like', $like));
    }

    /** Values for a FiberMap customer's master fields, cut to the customers table's column sizes. */
    public function masterValues(): array
    {
        return [
            'name' => mb_substr($this->name, 0, 255),
            'phone' => $this->phone === null ? null : mb_substr($this->phone, 0, 30),
            'address' => $this->address === null ? null : mb_substr($this->address, 0, 255),
        ];
    }

    /**
     * Applies Ticketing's ownership to customer input from a form: a linked customer keeps its code, and
     * whenever the (kept or newly chosen) code is a Ticketing customer, name/phone/address come from Ticketing.
     * Ticketing's location only fills an empty one; FiberMap's own location is never replaced.
     */
    public static function enforceOnto(?Customer $existing, array $data): array
    {
        if ($existing?->customer_code && static::where('ticketing_id', $existing->customer_code)->exists()) {
            $data['customer_code'] = $existing->customer_code;
        }

        $code = $data['customer_code'] ?? null;
        $ticketing = $code === null ? null : static::where('ticketing_id', (string) $code)->first();
        if (! $ticketing) {
            return $data;
        }

        $data = [...$data, ...$ticketing->masterValues()];

        $hasLocation = array_key_exists('lat', $data)
            ? $data['lat'] !== null && ($data['lng'] ?? null) !== null
            : $existing?->lat !== null;
        if (! $hasLocation && $ticketing->lat !== null && $ticketing->lng !== null) {
            $data['lat'] = $ticketing->lat;
            $data['lng'] = $ticketing->lng;
        }

        return $data;
    }
}
