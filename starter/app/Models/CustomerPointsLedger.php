<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CustomerPointsLedger extends Model
{
    public $timestamps = false;
    protected $fillable = ['customer_id', 'points_change', 'balance_after', 'reason', 'reference_number', 'created_by', 'created_at'];
    protected function casts(): array { return ['points_change' => 'integer', 'balance_after' => 'integer', 'created_at' => 'datetime']; }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
}
