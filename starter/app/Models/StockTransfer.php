<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StockTransfer extends Model
{
    protected $hidden = ['idempotency_key', 'request_fingerprint'];
    protected $fillable = ['transfer_number', 'idempotency_key', 'request_fingerprint', 'from_location_id', 'to_location_id', 'status', 'transferred_at', 'notes', 'created_by', 'approved_by'];
    protected function casts(): array { return ['transferred_at' => 'datetime']; }
    public function fromLocation(): BelongsTo { return $this->belongsTo(Location::class, 'from_location_id'); }
    public function toLocation(): BelongsTo { return $this->belongsTo(Location::class, 'to_location_id'); }
    public function items(): HasMany { return $this->hasMany(StockTransferItem::class); }
}
