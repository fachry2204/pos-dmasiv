<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Services\ProductVariantService;
use App\Support\InternalBarcode;
use App\Support\SafeDelete;
use App\Support\WordSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProductController
{
    private const MONEY = ['numeric', 'min:0', 'max:999999999999'];

    /**
     * Sellable rows only (standalone products and variants). The Products page passes with_groups=1
     * to also receive the group rows that hold the shared details of products sold in variants.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);
        $products = Product::query()->with(['category:id,name', 'parent:id,name'])
            ->when(! $request->boolean('with_groups'), fn ($query) => $query->sellable())
            ->when($request->filled('search'), fn ($query) => WordSearch::apply($query, $request->string('search')->toString(), fn ($q, $like) => $q
                ->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like))))
            ->latest('id')->paginate(min(max($request->integer('per_page', 15), 1), 500));
        return response()->json($products);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);
        return response()->json($product->load(['category:id,name', 'parent:id,name']));
    }

    public function store(Request $request, ProductVariantService $variants): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        if ($request->boolean('has_variants')) {
            $data = $request->validate([
                'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'sku' => ['required', 'string', 'max:80', 'unique:products,sku'],
                'name' => ['required', 'string', 'max:180'], 'unit' => ['required', 'string', 'max:30'],
                'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
                ...$this->variantRules(),
            ]);
            $group = $variants->create($data);
            SafeDelete::audit($request, 'product.variants_created', Product::class, $group->id, ['sku' => $group->sku, 'variants' => count($data['variants'])]);
            return response()->json($this->withVariants($group), 201);
        }
        $data = $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'sku' => ['required', 'string', 'max:80', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:products,barcode'], 'name' => ['required', 'string', 'max:180'],
            'unit' => ['required', 'string', 'max:30'], 'cost_price' => ['required', ...self::MONEY],
            'selling_price' => ['required', ...self::MONEY], 'event_price' => ['nullable', ...self::MONEY],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        return response()->json(Product::create($data), 201);
    }

    public function update(Request $request, Product $product, ProductVariantService $variants): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        if ($product->parent_id && $request->has('variants')) {
            throw ValidationException::withMessages(['variants' => 'Ubah daftar varian lewat produk induknya, bukan lewat varian ini.']);
        }
        // A standalone product turns into the first variant of a new group (stock and history are kept).
        if ($request->boolean('has_variants') && ! $product->isGroup() && ! $product->parent_id) {
            $data = $request->validate([
                'sku' => ['sometimes', 'required', 'string', 'max:80'], 'name' => ['sometimes', 'required', 'string', 'max:180'], ...$this->variantRules(),
            ]);
            $group = $variants->convert($product, $data);
            SafeDelete::audit($request, 'product.converted_to_variants', Product::class, $product->id, ['group_id' => $group->id, 'variants' => count($data['variants'])]);
            return response()->json($this->withVariants($group));
        }
        if ($product->isGroup()) {
            $data = $request->validate([
                'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
                'sku' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('products', 'sku')->ignore($product->id)],
                'name' => ['sometimes', 'required', 'string', 'max:180'], 'unit' => ['sometimes', 'required', 'string', 'max:30'],
                'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
                ...($request->has('variants') ? $this->variantRules() : []),
            ]);
            $group = $variants->update($product, $data);
            SafeDelete::audit($request, 'product.variants_updated', Product::class, $product->id, ['changed' => array_keys($data)]);
            return response()->json($this->withVariants($group));
        }
        $data = $request->validate([
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'sku' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('products', 'sku')->ignore($product->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'barcode')->ignore($product->id)],
            'name' => ['sometimes', 'required', 'string', 'max:180'], 'unit' => ['sometimes', 'required', 'string', 'max:30'],
            'cost_price' => ['sometimes', 'required', ...self::MONEY], 'selling_price' => ['sometimes', 'required', ...self::MONEY],
            'event_price' => ['sometimes', 'nullable', ...self::MONEY],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        // The name of a variant is built from its group and its values, so it is not edited directly.
        if ($product->parent_id) unset($data['name']);
        $product->update($data);
        return response()->json($product->refresh());
    }

    /** Give products without a barcode an internal EAN-13 code (prefix 200). Existing barcodes are kept. */
    public function generateBarcodes(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $data = $request->validate(['product_ids' => ['required', 'array', 'min:1', 'max:500'], 'product_ids.*' => ['integer', 'distinct', 'exists:products,id']]);
        $assigned = [];
        DB::transaction(function () use ($data, &$assigned, $request): void {
            $products = Product::query()->sellable()->whereIn('id', $data['product_ids'])->whereNull('barcode')->lockForUpdate()->get();
            foreach ($products as $product) {
                $code = InternalBarcode::forProduct($product->id);
                if (Product::query()->where('barcode', $code)->exists()) continue;
                $product->update(['barcode' => $code]);
                $assigned[] = ['id' => $product->id, 'barcode' => $code];
            }
            if ($assigned) {
                DB::table('audit_logs')->insert([
                    'user_id' => $request->user()->id, 'action' => 'products.barcodes_generated', 'subject_type' => Product::class, 'subject_id' => null,
                    'after_data' => json_encode($assigned), 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
                ]);
            }
        });
        return response()->json(['assigned' => $assigned]);
    }

    /** A group is deleted together with its variants, but only when none of them was ever used. */
    public function destroy(Request $request, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        if ($product->isGroup()) {
            $children = Product::query()->where('parent_id', $product->id)->get();
            foreach ($children as $child) {
                SafeDelete::guard("Varian {$child->variant_label}", ProductVariantService::usage($child));
            }
            DB::transaction(function () use ($product, $children, $request): void {
                SafeDelete::audit($request, 'product.deleted', Product::class, $product->id, ['sku' => $product->sku, 'name' => $product->name, 'variants' => $children->count()]);
                foreach ($children as $child) {
                    DB::table('stock_balances')->where('product_id', $child->id)->delete();
                    $child->delete();
                }
                $product->delete();
            });
            return response()->json(['message' => "Produk dan {$children->count()} variannya dihapus."]);
        }
        SafeDelete::guard('Produk', ProductVariantService::usage($product));
        $groupDeleted = false;
        DB::transaction(function () use ($product, $request, &$groupDeleted): void {
            SafeDelete::audit($request, 'product.deleted', Product::class, $product->id, ['sku' => $product->sku, 'name' => $product->name]);
            DB::table('stock_balances')->where('product_id', $product->id)->delete();
            $parentId = $product->parent_id;
            $product->delete();
            // The last variant removed takes its empty group with it.
            if ($parentId && ! Product::query()->where('parent_id', $parentId)->exists()) {
                Product::query()->whereKey($parentId)->delete();
                $groupDeleted = true;
            }
        });
        return response()->json(['message' => $groupDeleted ? 'Varian dihapus. Produk induknya ikut dihapus karena tidak ada varian lagi.' : 'Produk dihapus.']);
    }

    private function withVariants(Product $group): Product
    {
        return $group->load(['category:id,name'])->setRelation('variants', Product::query()->where('parent_id', $group->id)->orderBy('id')->get());
    }

    /** @return array<string, array<int|string, mixed>> */
    private function variantRules(): array
    {
        $money = ['required', ...self::MONEY];
        return [
            'has_variants' => ['sometimes', 'boolean'],
            'options' => ['required', 'array', 'min:1', 'max:3'], 'options.*.name' => ['required', 'string', 'max:40', 'distinct:ignore_case'],
            'options.*.values' => ['required', 'array', 'min:1', 'max:30'], 'options.*.values.*' => ['required', 'string', 'max:40', 'distinct:ignore_case'],
            'variants' => ['required', 'array', 'min:1', 'max:200'], 'variants.*.id' => ['nullable', 'integer'],
            'variants.*.values' => ['required', 'array', 'min:1', 'max:3'], 'variants.*.values.*' => ['required', 'string', 'max:40'],
            'variants.*.sku' => ['required', 'string', 'max:80'], 'variants.*.barcode' => ['nullable', 'string', 'max:100'],
            'variants.*.cost_price' => $money, 'variants.*.selling_price' => $money, 'variants.*.event_price' => ['nullable', ...self::MONEY],
            'variants.*.is_active' => ['sometimes', 'boolean'],
        ];
    }
}
