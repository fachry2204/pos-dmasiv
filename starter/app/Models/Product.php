<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Product extends Model
{
    protected $fillable = ['category_id', 'sku', 'barcode', 'name', 'unit', 'cost_price', 'selling_price', 'event_price', 'low_stock_threshold', 'is_active'];
    protected function casts(): array
    {
        return ['cost_price' => 'decimal:2', 'selling_price' => 'decimal:2', 'event_price' => 'decimal:2', 'low_stock_threshold' => 'integer', 'is_active' => 'boolean'];
    }
    public function category(): BelongsTo { return $this->belongsTo(Category::class); }
}
