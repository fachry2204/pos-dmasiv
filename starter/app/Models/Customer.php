<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Customer extends Model
{
    protected $fillable = ['customer_code', 'name', 'phone', 'email', 'address', 'is_member', 'member_number', 'membership_tier_id', 'points_balance', 'joined_at', 'birth_date', 'notes', 'is_active'];
    protected function casts(): array { return ['is_member' => 'boolean', 'points_balance' => 'integer', 'joined_at' => 'date', 'birth_date' => 'date', 'is_active' => 'boolean']; }
    public function membershipTier(): BelongsTo { return $this->belongsTo(MembershipTier::class); }
    public function pointsLedger(): HasMany { return $this->hasMany(CustomerPointsLedger::class); }
}
