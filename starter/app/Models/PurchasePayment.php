<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PurchasePayment extends Model
{
    protected $fillable = ['purchase_id', 'amount', 'method', 'reference_number', 'paid_at', 'notes', 'created_by'];
    protected function casts(): array { return ['amount' => 'decimal:2', 'paid_at' => 'datetime']; }
    public function purchase(): BelongsTo { return $this->belongsTo(Purchase::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
