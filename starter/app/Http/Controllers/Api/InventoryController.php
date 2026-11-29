<?php

namespace App\Http\Controllers\Api;

use App\Models\Location;
use App\Models\StockBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InventoryController
{
    public function summary(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);
        $balances = StockBalance::query()->with([
            'product:id,sku,barcode,name,unit,cost_price,selling_price,low_stock_threshold,is_active,category_id',
            'product.category:id,name', 'location:id,code,name,type',
        ])
            ->when($request->filled('location_id'), fn ($query) => $query->where('location_id', $request->integer('location_id')))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $query->whereHas('product', fn ($product) => $product->where('name', 'like', $term)->orWhere('sku', 'like', $term)->orWhere('barcode', 'like', $term));
            })
            ->when($request->boolean('low_stock'), function ($query): void {
                $query->join('products as p', 'p.id', '=', 'stock_balances.product_id')
                    ->whereRaw('(stock_balances.quantity - stock_balances.reserved_quantity) <= p.low_stock_threshold')
                    ->select('stock_balances.*');
            })
            ->orderBy('stock_balances.location_id')->orderBy('stock_balances.product_id')
            ->paginate(min(max($request->integer('per_page', 30), 1), 100));
        return response()->json($balances);
    }

    public function locations(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);
        return response()->json(Location::query()->where('is_active', true)->orderBy('type')->orderBy('name')->get());
    }

    public function lowStock(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);
        $items = StockBalance::query()->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->where('products.is_active', true)
            ->whereRaw('(stock_balances.quantity - stock_balances.reserved_quantity) <= products.low_stock_threshold')
            ->select([
                'stock_balances.id', 'stock_balances.quantity', 'stock_balances.reserved_quantity',
                'products.id as product_id', 'products.sku', 'products.name as product_name', 'products.unit', 'products.low_stock_threshold',
                'locations.id as location_id', 'locations.name as location_name',
            ])->orderBy('locations.name')->orderBy('products.name')->get();
        return response()->json($items);
    }
}
