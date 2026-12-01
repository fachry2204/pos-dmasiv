<?php

namespace App\Http\Controllers\Api;

use App\Models\Category;
use Illuminate\Http\JsonResponse;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CategoryController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);
        return response()->json(Category::query()->withCount(['products' => fn ($query) => $query->sellable()])->orderBy('name')->get());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'unique:categories,name'], 'description' => ['nullable', 'string'], 'is_active' => ['sometimes', 'boolean']]);
        return response()->json(Category::query()->create($data), 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('categories', 'name')->ignore($category->id)],
            'description' => ['sometimes', 'nullable', 'string'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        $category->update($data);
        return response()->json($category->refresh());
    }

    public function destroy(Request $request, Category $category): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);
        SafeDelete::guard('Kategori', ['produk' => SafeDelete::count('products', 'category_id', $category->id)]);
        SafeDelete::audit($request, 'category.deleted', Category::class, $category->id, ['name' => $category->name]);
        $category->delete();
        return response()->json(['message' => 'Kategori dihapus.']);
    }
}
