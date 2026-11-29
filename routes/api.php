<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OfflineDeviceController;
use App\Http\Controllers\Api\OfflineSyncController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\MembershipTierController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\StockAdjustmentController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventClosingController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\StockTransferController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/offline/sync', [OfflineSyncController::class, 'store'])->middleware('throttle:60,1');
Route::post('/offline/devices/{device}/heartbeat', [OfflineDeviceController::class, 'heartbeat'])->middleware('throttle:120,1');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/dashboard', DashboardController::class);

    Route::get('/offline/devices', [OfflineDeviceController::class, 'index']);
    Route::post('/offline/devices', [OfflineDeviceController::class, 'store']);
    Route::get('/offline/devices/{device}/allocations', [OfflineDeviceController::class, 'allocations']);
    Route::post('/offline/devices/{device}/allocations', [OfflineDeviceController::class, 'allocate']);
    Route::post('/offline/devices/{device}/grants', [OfflineDeviceController::class, 'issueGrant']);
    Route::post('/offline/bootstrap', [OfflineDeviceController::class, 'bootstrap']);
    Route::patch('/offline/devices/{device}/revoke', [OfflineDeviceController::class, 'revoke']);
    Route::post('/offline/devices/{device}/reconcile-allocations', [OfflineDeviceController::class, 'reconcileAllocations']);
    Route::get('/offline/monitoring', [OfflineDeviceController::class, 'monitoring']);

    Route::apiResource('products', ProductController::class)->only(['index', 'show', 'store', 'update']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::patch('/categories/{category}', [CategoryController::class, 'update']);

    Route::get('/inventory/summary', [InventoryController::class, 'summary']);
    Route::get('/inventory/locations', [InventoryController::class, 'locations']);
    Route::get('/inventory/low-stock', [InventoryController::class, 'lowStock']);
    Route::post('/inventory/adjustments', [StockAdjustmentController::class, 'store']);
    Route::get('/inventory/movements', [StockAdjustmentController::class, 'movements']);

    Route::get('/transfers', [StockTransferController::class, 'index']);
    Route::post('/transfers', [StockTransferController::class, 'store']);
    Route::post('/transfers/{transfer}/receive', [StockTransferController::class, 'receive']);

    Route::get('/staff', [StaffController::class, 'index']);
    Route::get('/events', [EventController::class, 'index']);
    Route::post('/events', [EventController::class, 'store']);
    Route::get('/events/{event}', [EventController::class, 'show']);
    Route::post('/events/{event}/activate', [EventController::class, 'activate']);
    Route::post('/events/{event}/assignments', [EventController::class, 'assign']);
    Route::post('/events/{event}/closing', [EventClosingController::class, 'store']);
    Route::post('/event-closings/{closing}/approve', [EventClosingController::class, 'approve']);

    Route::get('/customers', [CustomerController::class, 'index']);
    Route::post('/customers', [CustomerController::class, 'store']);
    Route::post('/customers/{customer}/activate-member', [CustomerController::class, 'activateMember']);
    Route::get('/membership-tiers', [CustomerController::class, 'tiers']);
    Route::get('/membership-tiers/manage', [MembershipTierController::class, 'index']);
    Route::post('/membership-tiers', [MembershipTierController::class, 'store']);
    Route::patch('/membership-tiers/{tier}', [MembershipTierController::class, 'update']);

    Route::get('/promotions', [PromotionController::class, 'index']);
    Route::post('/promotions', [PromotionController::class, 'store']);
    Route::get('/vouchers', [VoucherController::class, 'index']);
    Route::post('/vouchers', [VoucherController::class, 'store']);

    Route::get('/sales', [SaleController::class, 'index']);
    Route::post('/sales', [SaleController::class, 'store']);
    Route::get('/sales/{sale}', [SaleController::class, 'show']);
});
