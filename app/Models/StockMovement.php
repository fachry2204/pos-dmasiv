<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StockMovement extends Model
{
    public $timestamps = false;
    protected $fillable = ['product_id', 'location_id', 'related_location_id', 'movement_type', 'quantity', 'reference_type', 'reference_number', 'notes', 'created_by', 'created_at'];
    protected function casts(): array { return ['quantity' => 'integer', 'created_at' => 'datetime']; }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
}
