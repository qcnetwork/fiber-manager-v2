<?php

namespace App\Models;

use Database\Factories\InstallRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstallRequest extends Model
{
    /** @use HasFactory<InstallRequestFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id', 'submitted_by_name', 'qcnet_id', 'name', 'phone_wa', 'address', 'package_name',
        'note', 'lat', 'lng', 'status', 'status_note', 'status_updated_at',
    ];

    protected $attributes = [
        'status' => 'Pending',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Administrators see every request; everyone else only their own.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdministrator()) {
            $query->where('user_id', $user->id);
        }
    }
}
