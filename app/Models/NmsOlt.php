<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** An OLT as the Provolt NMS knows it (id = Provolt's id); mapped to a FiberMap OLT through olts.provolt_olt_id. */
class NmsOlt extends Model
{
    public $incrementing = false;

    protected $fillable = ['id', 'name', 'model', 'online', 'onu_count', 'watcher', 'synced_at'];

    protected function casts(): array
    {
        return [
            'online' => 'boolean',
            'onu_count' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /** The FiberMap OLT it is mapped to, in any area. */
    public function olt(): HasOne
    {
        return $this->hasOne(Olt::class, 'provolt_olt_id')->withoutGlobalScope('area');
    }

    public function onus(): HasMany
    {
        return $this->hasMany(Onu::class);
    }
}
