<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OfflineGrant extends Model
{
    protected $hidden = ['token_hash'];

    protected $fillable = [
        'uuid', 'pos_device_id', 'user_id', 'location_id', 'event_id', 'token_hash',
        'permissions', 'issued_at', 'expires_at', 'revoked_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo { return $this->belongsTo(PosDevice::class, 'pos_device_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function event(): BelongsTo { return $this->belongsTo(Event::class); }
}
