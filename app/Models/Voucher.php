<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Voucher extends Model
{
    protected $fillable = ['code', 'promotion_id', 'customer_id', 'usage_limit', 'usage_count', 'expires_at', 'is_active'];
    protected function casts(): array { return ['usage_limit' => 'integer', 'usage_count' => 'integer', 'expires_at' => 'datetime', 'is_active' => 'boolean']; }
    public function promotion(): BelongsTo { return $this->belongsTo(Promotion::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
}
