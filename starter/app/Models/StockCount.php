<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StockCount extends Model
{
    protected $fillable = ['count_number', 'location_id', 'status', 'notes', 'created_by', 'finalized_by', 'finalized_at'];
    protected function casts(): array { return ['finalized_at' => 'datetime']; }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function items(): HasMany { return $this->hasMany(StockCountItem::class); }
}
