<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Purchase extends Model
{
    protected $hidden = ['idempotency_key'];
    protected $fillable = ['purchase_number', 'idempotency_key', 'supplier_id', 'supplier_invoice_number', 'location_id', 'purchase_date', 'due_date', 'subtotal', 'discount_amount', 'grand_total', 'paid_amount', 'returned_amount', 'status', 'received_at', 'received_by', 'notes', 'created_by'];
    protected function casts(): array { return ['purchase_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'paid_amount' => 'decimal:2', 'received_at' => 'datetime', 'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'grand_total' => 'decimal:2']; }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function receiver(): BelongsTo { return $this->belongsTo(User::class, 'received_by'); }
    public function payments(): HasMany { return $this->hasMany(PurchasePayment::class); }
    public function items(): HasMany { return $this->hasMany(PurchaseItem::class); }
}
