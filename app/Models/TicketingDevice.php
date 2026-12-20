<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Local copy of an SN device (modem / ONT) that Ticketing records at a customer (its "Gudang Pelanggan").
 * ticketing_customer_id is the Ticketing customer id, so a FiberMap customer owns it when customer_code matches.
 */
class TicketingDevice extends Model
{
    protected $fillable = [
        'serial_number', 'sn_key', 'mac', 'item_code', 'item_name', 'ticketing_customer_id', 'is_installed',
        'installed_at', 'technician', 'ticket_number', 'removed_at', 'removed_reason', 'remote_updated_at', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'is_installed' => 'boolean',
            'installed_at' => 'date',
            'removed_at' => 'datetime',
            'remote_updated_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function scopeInstalled(Builder $query): void
    {
        $query->where('is_installed', true);
    }
}
