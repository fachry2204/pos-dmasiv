<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MembershipTier extends Model
{
    protected $fillable = ['name', 'code', 'minimum_points', 'discount_percent', 'can_earn_points', 'is_active'];
    protected function casts(): array { return ['minimum_points' => 'integer', 'discount_percent' => 'decimal:2', 'can_earn_points' => 'boolean', 'is_active' => 'boolean']; }
    public function customers(): HasMany { return $this->hasMany(Customer::class); }
}
