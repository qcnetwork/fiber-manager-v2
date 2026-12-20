<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An ONU as Provolt reports it (copied every two minutes by nms:sinkron), with the FiberMap customer it belongs to.
 * Its key at Provolt is nms_olt_id + pon_port ("1/2/13") + onu_number.
 */
class Onu extends Model
{
    public const LOGGING = 1;

    public const LOS = 2;

    public const SYNC = 3;

    public const ONLINE = 4;

    public const DYING_GASP = 5;

    public const AUTH_FAILED = 6;

    public const OFFLINE = 7;

    /** Provolt's status codes; anything else is Unknown. */
    public const STATUSES = [
        self::LOGGING => 'Logging',
        self::LOS => 'LOS',
        self::SYNC => 'Sync',
        self::ONLINE => 'Online',
        self::DYING_GASP => 'Dying Gasp',
        self::AUTH_FAILED => 'Auth Failed',
        self::OFFLINE => 'Offline',
    ];

    /** Transitional statuses: shown, but never counted as a change. */
    public const TRANSITIONAL = [self::LOGGING, self::SYNC];

    /** Down: the customer has no service. */
    public const DOWN = [self::LOS, self::DYING_GASP, self::AUTH_FAILED, self::OFFLINE];

    protected $fillable = [
        'nms_olt_id', 'pon_port', 'onu_number', 'serial_number', 'sn_key', 'pppoe_username', 'name', 'status',
        'status_code', 'stable_code', 'status_changed_at', 'rx_power', 'tx_power', 'customer_id', 'matched_by',
        'area_id', 'polled_at',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'stable_code' => 'integer',
            'rx_power' => 'float',
            'tx_power' => 'float',
            'status_changed_at' => 'datetime',
            'polled_at' => 'datetime',
        ];
    }

    public static function statusLabel(?int $code): string
    {
        return self::STATUSES[$code] ?? 'Unknown';
    }

    public static function isStable(int $code): bool
    {
        return ! in_array($code, self::TRANSITIONAL, true);
    }

    public function nmsOlt(): BelongsTo
    {
        return $this->belongsTo(NmsOlt::class);
    }

    /** Not subject to the area scope: the ONU's own area_id decides who sees it. */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope('area');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OnuEvent::class)->latest('detected_at');
    }

    /** ONUs a user may see: their area's, and those whose area is unknown (better shown than an outage hidden). */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->seesAllAreas()) {
            $column = $query->qualifyColumn('area_id');
            $query->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, $user->area_id));
        }
    }

    /** The ONU in the customer panel: status, signal, where it hangs on the OLT, and its last status changes. */
    public function panelData(): array
    {
        $this->loadMissing(['nmsOlt.olt:id,code,provolt_olt_id', 'events' => fn ($q) => $q->limit(10)]);

        return [
            'id' => $this->id,
            'olt' => $this->nmsOlt?->olt?->code ?? $this->nmsOlt?->name,
            'pon_port' => $this->pon_port,
            'onu_number' => $this->onu_number,
            'serial_number' => $this->serial_number,
            'name' => $this->name,
            'status' => $this->status,
            'status_code' => $this->status_code,
            'rx_power' => $this->rx_power,
            'tx_power' => $this->tx_power,
            'status_changed_at' => $this->status_changed_at?->toIso8601String(),
            'matched_by' => $this->matched_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
            'events' => $this->events->map(fn (OnuEvent $e) => [
                'from' => $e->from_code === null ? null : self::statusLabel($e->from_code),
                'to' => self::statusLabel($e->to_code),
                'to_code' => $e->to_code,
                'at' => $e->detected_at->toIso8601String(),
            ])->all(),
        ];
    }

    /** The PON port as Provolt writes it in URLs: "1/2/13" becomes "1-2-13". */
    public function ponPath(): string
    {
        return str_replace('/', '-', $this->pon_port);
    }
}
