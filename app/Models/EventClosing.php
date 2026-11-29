<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class EventClosing extends Model
{
    protected $fillable = ['event_id', 'status', 'submitted_by', 'approved_by', 'submitted_at', 'approved_at', 'notes'];
    protected function casts(): array { return ['submitted_at' => 'datetime', 'approved_at' => 'datetime']; }
    public function event(): BelongsTo { return $this->belongsTo(Event::class); }
    public function items(): HasMany { return $this->hasMany(EventClosingItem::class); }
}
