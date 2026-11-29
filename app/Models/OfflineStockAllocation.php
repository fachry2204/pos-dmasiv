<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OfflineStockAllocation extends Model
{
    protected $fillable = [
        'pos_device_id', 'location_id', 'product_id', 'allocated_quantity',
        'consumed_quantity', 'status', 'expires_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'allocated_quantity' => 'integer',
            'consumed_quantity' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'pos_device_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
