<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change of an ONU between stable statuses (e.g. Online to LOS), seen by the sync, a refresh or the webhook. */
class OnuEvent extends Model
{
    protected $fillable = ['onu_id', 'from_code', 'to_code', 'rx_power', 'source', 'detected_at'];

    protected function casts(): array
    {
        return [
            'from_code' => 'integer',
            'to_code' => 'integer',
            'rx_power' => 'float',
            'detected_at' => 'datetime',
        ];
    }

    public function onu(): BelongsTo
    {
        return $this->belongsTo(Onu::class);
    }
}
