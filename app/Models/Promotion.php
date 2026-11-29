<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Promotion extends Model
{
    protected $fillable = ['code', 'name', 'discount_type', 'applies_to', 'discount_value', 'minimum_purchase', 'maximum_discount', 'membership_tier_id', 'starts_at', 'ends_at', 'usage_limit', 'usage_count', 'stackable', 'is_active', 'terms'];

    protected function casts(): array
    {
        return ['discount_value' => 'decimal:2', 'minimum_purchase' => 'decimal:2', 'maximum_discount' => 'decimal:2', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'usage_limit' => 'integer', 'usage_count' => 'integer', 'stackable' => 'boolean', 'is_active' => 'boolean'];
    }
    public function membershipTier(): BelongsTo { return $this->belongsTo(MembershipTier::class); }
    public function products(): BelongsToMany { return $this->belongsToMany(Product::class, 'promotion_products'); }
    public function categories(): BelongsToMany { return $this->belongsToMany(Category::class, 'promotion_products'); }
    public function vouchers(): HasMany { return $this->hasMany(Voucher::class); }
}
