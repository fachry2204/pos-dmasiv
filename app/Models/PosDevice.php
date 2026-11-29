<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class PosDevice extends Model
{
    protected $hidden = ['device_token_hash'];

    protected $fillable = [
        'uuid', 'device_token_hash', 'name', 'platform', 'registered_by', 'pending_transactions_count',
        'last_pending_report_at', 'last_seen_at', 'last_sync_at', 'revoked_at', 'revoked_by', 'revocation_reason',
    ];

    protected function casts(): array
    {
        return [
            'pending_transactions_count' => 'integer',
            'last_pending_report_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function registrant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'pos_device_id');
    }
}
