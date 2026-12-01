<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rule;

final class Product extends Model
{
    protected $fillable = [
        'parent_id', 'category_id', 'sku', 'barcode', 'name', 'variant_label', 'variant_values', 'variant_options', 'unit',
        'cost_price', 'selling_price', 'event_price', 'low_stock_threshold', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2', 'selling_price' => 'decimal:2', 'event_price' => 'decimal:2', 'low_stock_threshold' => 'integer', 'is_active' => 'boolean',
            'variant_values' => 'array', 'variant_options' => 'array',
        ];
    }

    public function category(): BelongsTo { return $this->belongsTo(Category::class); }
    public function parent(): BelongsTo { return $this->belongsTo(self::class, 'parent_id'); }
    public function variantRows(): HasMany { return $this->hasMany(self::class, 'parent_id'); }

    /** A group row holds the shared details of a product that is sold in variants; it never has stock. */
    public function isGroup(): bool { return ! empty($this->variant_options); }

    /** Rows that can be sold, counted and stocked: standalone products and variants, but not group rows. */
    public function scopeSellable(Builder $query): Builder { return $query->whereNull('variant_options'); }

    /** Validation rule for "product_id" fields of anything that moves stock or money. */
    public static function sellableExists(): Exists { return Rule::exists('products', 'id')->whereNull('variant_options'); }
}
