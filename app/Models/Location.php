<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Location extends Model
{
    protected $fillable = ['code', 'name', 'type', 'address', 'is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
    public function stockBalances(): HasMany { return $this->hasMany(StockBalance::class); }
    public function events(): HasMany { return $this->hasMany(Event::class); }
}
