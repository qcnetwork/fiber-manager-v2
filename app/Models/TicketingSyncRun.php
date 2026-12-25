<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One pull of customers and SN devices from the Ticketing API; user is who pressed "Sinkron sekarang" (null = scheduler). */
class TicketingSyncRun extends Model
{
    public const MODE_FULL = 'penuh';

    public const MODE_CHANGED = 'berubah';

    protected $fillable = [
        'user_id', 'mode', 'started_at', 'finished_at', 'fetched', 'created', 'changed', 'customers_updated',
        'customers_added', 'devices_fetched', 'serials_filled', 'error',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
