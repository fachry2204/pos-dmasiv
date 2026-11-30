<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StockCountItem extends Model
{
    protected $fillable = ['stock_count_id', 'product_id', 'system_quantity', 'counted_quantity', 'difference', 'notes'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
