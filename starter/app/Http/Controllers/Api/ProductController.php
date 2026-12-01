<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\InternalBarcode;
use App\Support\WordSearch;
use Illuminate\Support\Facades\DB;

final class ProductController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);
        $products = Product::query()->with('category:id,name')
            ->when($request->filled('search'), fn ($query) => WordSearch::apply($query, $request->string('search')->toString(), fn ($q, $like) => $q
                ->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like))))
            ->latest('id')->paginate(min(max($request->integer('per_page', 15), 1), 500));
        return response()->json($products);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);
        return response()->json($product->load('category:id,name'));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $data = $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'sku' => ['required', 'string', 'max:80', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:products,barcode'], 'name' => ['required', 'string', 'max:180'],
            'unit' => ['required', 'string', 'max:30'], 'cost_price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'selling_price' => ['required', 'numeric', 'min:0', 'max:999999999999'], 'event_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        return response()->json(Product::create($data), 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $data = $request->validate([
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'sku' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('products', 'sku')->ignore($product->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'barcode')->ignore($product->id)],
            'name' => ['sometimes', 'required', 'string', 'max:180'], 'unit' => ['sometimes', 'required', 'string', 'max:30'],
            'cost_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999999999'], 'selling_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999999999'],
            'event_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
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
            $products = Product::query()->whereIn('id', $data['product_ids'])->whereNull('barcode')->lockForUpdate()->get();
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

    public function destroy(Request $request, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        SafeDelete::guard('Produk', [
            'riwayat stok' => SafeDelete::count('stock_movements', 'product_id', $product->id),
            'saldo stok' => DB::table('stock_balances')->where('product_id', $product->id)->where('quantity', '!=', 0)->count(),
            'penjualan' => SafeDelete::count('sale_items', 'product_id', $product->id),
            'pembelian' => SafeDelete::count('purchase_items', 'product_id', $product->id),
            'transfer stok' => SafeDelete::count('stock_transfer_items', 'product_id', $product->id),
            'stok opname' => SafeDelete::count('stock_count_items', 'product_id', $product->id),
            'penutupan event' => SafeDelete::count('event_closing_items', 'product_id', $product->id),
        ]);
        DB::transaction(function () use ($product, $request): void {
            SafeDelete::audit($request, 'product.deleted', Product::class, $product->id, ['sku' => $product->sku, 'name' => $product->name]);
            DB::table('stock_balances')->where('product_id', $product->id)->delete();
            $product->delete();
        });
        return response()->json(['message' => 'Produk dihapus.']);
    }
}
