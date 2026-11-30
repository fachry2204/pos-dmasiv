<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Expense extends Model
{
    protected $fillable = ['expense_number', 'event_id', 'category', 'description', 'amount', 'expense_date', 'created_by'];
    protected function casts(): array { return ['amount' => 'decimal:2', 'expense_date' => 'date:Y-m-d']; }
    public function event(): BelongsTo { return $this->belongsTo(Event::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
