<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class EventClosingItem extends Model
{
    protected $fillable = ['event_closing_id', 'product_id', 'system_quantity', 'counted_quantity', 'return_quantity', 'damaged_quantity', 'missing_quantity', 'notes'];
    protected function casts(): array { return ['system_quantity' => 'integer', 'counted_quantity' => 'integer', 'return_quantity' => 'integer', 'damaged_quantity' => 'integer', 'missing_quantity' => 'integer']; }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
