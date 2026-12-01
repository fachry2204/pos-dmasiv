<?php

namespace App\Services;

use App\Models\Product;
use App\Support\InternalBarcode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Products sold in variants (colour, size, ...). Each variant is a product row with its own SKU,
 * barcode, prices and stock, linked to a group row. Everything that already works per product
 * (stock, sales, purchases, transfers, counts, labels, reports) therefore works per variant.
 */
final class ProductVariantService
{
    private const SEPARATOR = ' — ';

    public static function label(array $options, array $values): string
    {
        return collect($options)->map(fn ($option) => $values[$option['name']] ?? null)->filter()->implode(' / ');
    }

    /** @param array<string, mixed> $data validated request: name, sku, category_id, unit, low_stock_threshold, is_active, options, variants */
    public function create(array $data): Product
    {
        return DB::transaction(function () use ($data): Product {
            $options = $this->normalizeOptions($data['options']);
            $variants = $this->normalizeVariants($options, $data['variants']);
            $this->assertUnique($data['sku'], $variants, []);
            $group = Product::query()->create([
                'category_id' => $data['category_id'] ?? null, 'sku' => $data['sku'], 'barcode' => null, 'name' => $data['name'], 'unit' => $data['unit'],
                'cost_price' => 0, 'selling_price' => 0, 'event_price' => null, 'low_stock_threshold' => $data['low_stock_threshold'] ?? 5,
                'is_active' => $data['is_active'] ?? true, 'variant_options' => $options,
            ]);
            foreach ($variants as $variant) {
                $this->createChild($group, $options, $variant);
            }

            return $group;
        });
    }

    /** Update the shared details and upsert variants: rows with an id are updated, rows without one are added. */
    public function update(Product $group, array $data): Product
    {
        return DB::transaction(function () use ($group, $data): Product {
            $group = Product::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            $children = Product::query()->where('parent_id', $group->id)->get()->keyBy('id');
            $options = $this->mergeExistingValues($this->normalizeOptions($data['options'] ?? $group->variant_options), $children);
            $variants = isset($data['variants']) ? $this->normalizeVariants($options, $data['variants']) : [];
            foreach ($variants as $variant) {
                if (! empty($variant['id']) && ! $children->has((int) $variant['id'])) {
                    throw ValidationException::withMessages(['variants' => 'Ada varian yang bukan milik produk ini.']);
                }
            }
            $this->assertUnique($data['sku'] ?? $group->sku, $variants, $children->keys()->all(), $group->id);
            $this->assertNoDuplicateCombination($variants, $children);

            $wasActive = (bool) $group->is_active;
            $fields = array_intersect_key($data, array_flip(['category_id', 'sku', 'name', 'unit', 'low_stock_threshold', 'is_active']));
            $group->update([...$fields, 'variant_options' => $options]);
            $group->refresh();

            foreach ($variants as $variant) {
                if (! empty($variant['id'])) {
                    $child = $children->get((int) $variant['id']);
                    $child->update([
                        'sku' => $variant['sku'], 'barcode' => $variant['barcode'] ?: $child->barcode,
                        'cost_price' => $variant['cost_price'], 'selling_price' => $variant['selling_price'], 'event_price' => $variant['event_price'],
                        'is_active' => $variant['is_active'] ?? $child->is_active, 'variant_values' => $variant['values'],
                    ]);
                } else {
                    $this->createChild($group, $options, $variant);
                }
            }
            $this->syncChildrenWithGroup($group, $options, $wasActive !== (bool) $group->is_active);

            return $group;
        });
    }

    /** An existing standalone product becomes the first variant of a new group, keeping its stock and history. */
    public function convert(Product $product, array $data): Product
    {
        if ($product->isGroup() || $product->parent_id) {
            throw ValidationException::withMessages(['variants' => 'Produk ini sudah memakai varian.']);
        }

        return DB::transaction(function () use ($product, $data): Product {
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $options = $this->normalizeOptions($data['options']);
            $variants = $this->normalizeVariants($options, $data['variants']);
            $current = collect($variants)->first(fn ($v) => (int) ($v['id'] ?? 0) === $product->id);
            if (! $current) {
                throw ValidationException::withMessages(['variants' => 'Pilih ukuran/warna untuk produk yang sedang diedit, supaya stok dan riwayatnya ikut ke varian itu.']);
            }
            $groupSku = $data['sku'] ?? $product->sku.'-GRUP';
            if ($groupSku === $product->sku) $groupSku .= '-GRUP';
            $this->assertUnique($groupSku, $variants, [$product->id]);
            $group = Product::query()->create([
                'category_id' => $product->category_id, 'sku' => $groupSku, 'name' => $data['name'] ?? $product->name, 'unit' => $product->unit,
                'cost_price' => 0, 'selling_price' => 0, 'low_stock_threshold' => $product->low_stock_threshold,
                'is_active' => $product->is_active, 'variant_options' => $options,
            ]);
            foreach ($variants as $variant) {
                if ((int) ($variant['id'] ?? 0) === $product->id) {
                    $label = self::label($options, $variant['values']);
                    $product->update([
                        'parent_id' => $group->id, 'variant_label' => $label, 'variant_values' => $variant['values'], 'name' => $group->name.self::SEPARATOR.$label,
                        'sku' => $variant['sku'], 'barcode' => $variant['barcode'] ?: $product->barcode,
                        'cost_price' => $variant['cost_price'], 'selling_price' => $variant['selling_price'], 'event_price' => $variant['event_price'],
                    ]);
                } else {
                    $this->createChild($group, $options, $variant);
                }
            }

            return $group;
        });
    }

    /** Whether a product (variant or standalone) is referenced by history, with a description of where. @return array<string, int> */
    public static function usage(Product $product): array
    {
        $count = fn (string $table, string $column = 'product_id') => DB::table($table)->where($column, $product->id)->count();

        return [
            'riwayat stok' => $count('stock_movements'),
            'saldo stok' => DB::table('stock_balances')->where('product_id', $product->id)->where('quantity', '!=', 0)->count(),
            'penjualan' => $count('sale_items'), 'pembelian' => $count('purchase_items'), 'transfer stok' => $count('stock_transfer_items'),
            'stok opname' => $count('stock_count_items'), 'penutupan event' => $count('event_closing_items'),
        ];
    }

    private function createChild(Product $group, array $options, array $variant): Product
    {
        $label = self::label($options, $variant['values']);
        $child = Product::query()->create([
            'parent_id' => $group->id, 'category_id' => $group->category_id, 'sku' => $variant['sku'], 'barcode' => $variant['barcode'] ?: null,
            'name' => $group->name.self::SEPARATOR.$label, 'variant_label' => $label, 'variant_values' => $variant['values'], 'unit' => $group->unit,
            'cost_price' => $variant['cost_price'], 'selling_price' => $variant['selling_price'], 'event_price' => $variant['event_price'],
            'low_stock_threshold' => $group->low_stock_threshold, 'is_active' => $group->is_active && ($variant['is_active'] ?? true),
        ]);
        if (! $child->barcode) {
            $code = InternalBarcode::forProduct($child->id);
            if (! Product::query()->where('barcode', $code)->exists()) $child->update(['barcode' => $code]);
        }

        return $child;
    }

    /** Keep name, category, unit and threshold of every variant in line with the group. */
    private function syncChildrenWithGroup(Product $group, array $options, bool $activeChanged): void
    {
        Product::query()->where('parent_id', $group->id)->get()->each(function (Product $child) use ($group, $options, $activeChanged): void {
            $label = self::label($options, (array) $child->variant_values);
            $fields = [
                'name' => $group->name.self::SEPARATOR.$label, 'variant_label' => $label, 'category_id' => $group->category_id,
                'unit' => $group->unit, 'low_stock_threshold' => $group->low_stock_threshold,
            ];
            if ($activeChanged) $fields['is_active'] = $group->is_active;
            $child->update($fields);
        });
    }

    /** @return list<array{name: string, values: list<string>}> */
    private function normalizeOptions(array $options): array
    {
        $result = [];
        foreach ($options as $option) {
            $name = trim((string) ($option['name'] ?? ''));
            $values = collect($option['values'] ?? [])->map(fn ($v) => trim((string) $v))->filter(fn ($v) => $v !== '')->unique()->values()->all();
            if ($name === '' || ! $values) {
                throw ValidationException::withMessages(['options' => 'Setiap atribut harus punya nama dan minimal satu pilihan.']);
            }
            $result[] = ['name' => $name, 'values' => $values];
        }
        if (! $result) throw ValidationException::withMessages(['options' => 'Tambahkan minimal satu atribut varian.']);

        return $result;
    }

    /** Values that existing variants already use stay available even if the form dropped them. */
    private function mergeExistingValues(array $options, Collection $children): array
    {
        foreach ($options as &$option) {
            foreach ($children as $child) {
                $value = ((array) $child->variant_values)[$option['name']] ?? null;
                if ($value !== null && ! in_array($value, $option['values'], true)) $option['values'][] = $value;
            }
        }

        return $options;
    }

    /** @return list<array<string, mixed>> */
    private function normalizeVariants(array $options, array $variants): array
    {
        $names = collect($options)->pluck('name')->all();
        $seen = [];
        $result = [];
        foreach ($variants as $variant) {
            $values = [];
            foreach ($options as $option) {
                $value = trim((string) (($variant['values'] ?? [])[$option['name']] ?? ''));
                if (! in_array($value, $option['values'], true)) {
                    throw ValidationException::withMessages(['variants' => "Pilihan {$option['name']} untuk salah satu varian tidak sesuai daftar atribut."]);
                }
                $values[$option['name']] = $value;
            }
            if (array_diff(array_keys($variant['values'] ?? []), $names)) {
                throw ValidationException::withMessages(['variants' => 'Ada atribut varian yang tidak dikenal.']);
            }
            $key = json_encode(array_values($values));
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['variants' => 'Kombinasi '.self::label($options, $values).' muncul lebih dari sekali.']);
            }
            $seen[$key] = true;
            $result[] = [
                'id' => isset($variant['id']) ? (int) $variant['id'] : null, 'values' => $values, 'sku' => trim((string) $variant['sku']),
                'barcode' => isset($variant['barcode']) ? trim((string) $variant['barcode']) : null,
                'cost_price' => $variant['cost_price'], 'selling_price' => $variant['selling_price'], 'event_price' => $variant['event_price'] ?? null,
                'is_active' => $variant['is_active'] ?? null,
            ];
        }

        return $result;
    }

    private function assertNoDuplicateCombination(array $variants, Collection $children): void
    {
        foreach ($variants as $variant) {
            if (! empty($variant['id'])) continue;
            $clash = $children->first(fn ($child) => array_values((array) $child->variant_values) === array_values($variant['values']));
            if ($clash) {
                throw ValidationException::withMessages(['variants' => "Varian {$clash->variant_label} sudah ada."]);
            }
        }
    }

    /** SKUs and barcodes must be unique inside the request and against every other product. */
    private function assertUnique(string $groupSku, array $variants, array $ownIds, ?int $groupId = null): void
    {
        $skus = collect($variants)->pluck('sku')->prepend($groupSku);
        $dup = $skus->map(fn ($s) => mb_strtolower($s))->duplicates()->first();
        if ($dup !== null) {
            throw ValidationException::withMessages(['variants' => "SKU {$dup} dipakai lebih dari sekali dalam produk ini."]);
        }
        $barcodes = collect($variants)->pluck('barcode')->filter();
        if ($barcodes->map(fn ($b) => mb_strtolower($b))->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['variants' => 'Ada barcode yang dipakai lebih dari sekali dalam produk ini.']);
        }
        $ignore = array_filter([...$ownIds, $groupId]);
        $takenSku = Product::query()->whereIn('sku', $skus->all())->whereNotIn('id', $ignore)->pluck('sku')->first();
        if ($takenSku) throw ValidationException::withMessages(['variants' => "SKU {$takenSku} sudah dipakai produk lain."]);
        if ($barcodes->isNotEmpty()) {
            $takenBarcode = Product::query()->whereIn('barcode', $barcodes->all())->whereNotIn('id', $ignore)->pluck('barcode')->first();
            if ($takenBarcode) throw ValidationException::withMessages(['variants' => "Barcode {$takenBarcode} sudah dipakai produk lain."]);
        }
    }
}
