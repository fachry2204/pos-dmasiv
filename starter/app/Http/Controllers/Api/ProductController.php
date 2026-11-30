<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProductController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);
        $products = Product::query()->with('category:id,name')
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('sku', 'like', $term)->orWhere('barcode', 'like', $term));
            })
            ->latest('id')->paginate(min(max($request->integer('per_page', 15), 1), 100));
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
            'unit' => ['required', 'string', 'max:30'], 'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'], 'event_price' => ['nullable', 'numeric', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean'],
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
            'cost_price' => ['sometimes', 'required', 'numeric', 'min:0'], 'selling_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'event_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        $product->update($data);
        return response()->json($product->refresh());
    }
}
