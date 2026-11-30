<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Sale extends Model
{
    protected $hidden = ['idempotency_key', 'request_fingerprint'];
    protected $fillable = ['sale_number', 'idempotency_key', 'request_fingerprint', 'location_id', 'event_id', 'customer_id', 'membership_tier_id', 'cashier_id', 'sales_person_id', 'channel', 'status', 'subtotal', 'discount_amount', 'membership_discount_amount', 'promotion_discount_amount', 'tax_amount', 'grand_total', 'paid_amount', 'change_amount', 'points_earned', 'promotion_code', 'voucher_code', 'customer_name_snapshot', 'member_number_snapshot', 'notes', 'completed_at', 'voided_at', 'voided_by', 'void_approved_by', 'void_reason', 'refunded_amount'];
    protected function casts(): array { return ['subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'grand_total' => 'decimal:2', 'paid_amount' => 'decimal:2', 'change_amount' => 'decimal:2', 'membership_discount_amount' => 'decimal:2', 'promotion_discount_amount' => 'decimal:2', 'points_earned' => 'integer', 'completed_at' => 'datetime', 'voided_at' => 'datetime']; }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function event(): BelongsTo { return $this->belongsTo(Event::class); }
    public function cashier(): BelongsTo { return $this->belongsTo(User::class, 'cashier_id'); }
    public function salesPerson(): BelongsTo { return $this->belongsTo(User::class, 'sales_person_id'); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function voidedBy(): BelongsTo { return $this->belongsTo(User::class, 'voided_by'); }
    public function voidApprover(): BelongsTo { return $this->belongsTo(User::class, 'void_approved_by'); }
    public function items(): HasMany { return $this->hasMany(SaleItem::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
}
