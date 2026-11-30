<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Supplier extends Model
{
    protected $fillable = ['code', 'name', 'contact_person', 'phone', 'email', 'address', 'notes', 'is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
    public function purchases(): HasMany { return $this->hasMany(Purchase::class); }
}
