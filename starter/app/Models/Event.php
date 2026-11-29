<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Event extends Model
{
    protected $fillable = ['location_id', 'event_code', 'name', 'venue', 'starts_at', 'ends_at', 'status', 'manager_id', 'notes', 'closed_at', 'closed_by'];
    protected function casts(): array { return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'closed_at' => 'datetime']; }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function manager(): BelongsTo { return $this->belongsTo(User::class, 'manager_id'); }
    public function sales(): HasMany { return $this->hasMany(Sale::class); }
    public function salesPersonAssignments(): HasMany { return $this->hasMany(EventAssignment::class); }
    public function closing(): HasMany { return $this->hasMany(EventClosing::class); }
}
