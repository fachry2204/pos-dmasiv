<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StockCountController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\MembershipTierController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\StockAdjustmentController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\EventClosingController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\StockTransferController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/me/password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1');

    Route::get('/dashboard', DashboardController::class);
    Route::get('/dashboard/insights', \App\Http\Controllers\Api\DashboardInsightController::class);

    Route::post('/products/generate-barcodes', [ProductController::class, 'generateBarcodes']);
    Route::apiResource('products', ProductController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::patch('/categories/{category}', [CategoryController::class, 'update']);
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

    Route::get('/inventory/summary', [InventoryController::class, 'summary']);
    Route::get('/inventory/locations', [InventoryController::class, 'locations']);
    Route::get('/inventory/low-stock', [InventoryController::class, 'lowStock']);
    Route::post('/inventory/adjustments', [StockAdjustmentController::class, 'store']);
    Route::get('/inventory/movements', [StockAdjustmentController::class, 'movements']);
    Route::get('/stock-counts', [StockCountController::class, 'index']);
    Route::post('/stock-counts', [StockCountController::class, 'store']);
    Route::get('/stock-counts/{stockCount}', [StockCountController::class, 'show']);
    Route::post('/stock-counts/{stockCount}/items', [StockCountController::class, 'record']);
    Route::post('/stock-counts/{stockCount}/finalize', [StockCountController::class, 'finalize']);
    Route::post('/stock-counts/{stockCount}/cancel', [StockCountController::class, 'cancel']);

    Route::get('/suppliers', [SupplierController::class, 'index']);
    Route::post('/suppliers', [SupplierController::class, 'store']);
    Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update']);
    Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);
    Route::get('/purchases', [PurchaseController::class, 'index']);
    Route::post('/purchases', [PurchaseController::class, 'store']);
    Route::get('/purchases/{purchase}', [PurchaseController::class, 'show']);
    Route::post('/purchases/{purchase}/receive', [PurchaseController::class, 'receive']);
    Route::post('/purchases/{purchase}/cancel', [PurchaseController::class, 'cancel']);
    Route::post('/purchases/{purchase}/payments', [PurchaseController::class, 'pay']);
    Route::post('/purchases/{purchase}/returns', [PurchaseController::class, 'returnItems']);
    Route::get('/supplier-payables', [PurchaseController::class, 'payables']);
    Route::get('/products/{product}/purchase-prices', [PurchaseController::class, 'productPriceHistory'])->whereNumber('product');

    Route::get('/transfers', [StockTransferController::class, 'index']);
    Route::post('/transfers', [StockTransferController::class, 'store']);
    Route::post('/transfers/{transfer}/receive', [StockTransferController::class, 'receive']);

    Route::get('/staff', [StaffController::class, 'index']);
    Route::get('/events', [EventController::class, 'index']);
    Route::post('/events', [EventController::class, 'store']);
    Route::get('/events/{event}', [EventController::class, 'show']);
    Route::patch('/events/{event}', [EventController::class, 'update']);
    Route::delete('/events/{event}', [EventController::class, 'destroy']);
    Route::post('/events/{event}/activate', [EventController::class, 'activate']);
    Route::post('/events/{event}/assignments', [EventController::class, 'assign']);
    Route::post('/events/{event}/closing', [EventClosingController::class, 'store']);
    Route::post('/event-closings/{closing}/approve', [EventClosingController::class, 'approve']);

    Route::get('/settings', [SettingsController::class, 'show']);
    Route::patch('/settings', [SettingsController::class, 'update']);
    Route::get('/store-profile', [SettingsController::class, 'storeProfile']);
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::patch('/users/{user}', [UserController::class, 'update']);
    Route::get('/roles', [UserController::class, 'roles']);
    Route::get('/audit-logs', [AuditLogController::class, 'index']);
    Route::get('/notifications', NotificationController::class);

    Route::get('/customers', [CustomerController::class, 'index']);
    Route::patch('/customers/{customer}', [CustomerController::class, 'update']);
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy']);
    Route::post('/customers/{customer}/redeem-points', [CustomerController::class, 'redeemPoints']);
    Route::post('/customers', [CustomerController::class, 'store']);
    Route::post('/customers/{customer}/activate-member', [CustomerController::class, 'activateMember']);
    Route::get('/membership-tiers', [CustomerController::class, 'tiers']);
    Route::get('/membership-tiers/manage', [MembershipTierController::class, 'index']);
    Route::post('/membership-tiers', [MembershipTierController::class, 'store']);
    Route::patch('/membership-tiers/{tier}', [MembershipTierController::class, 'update']);

    Route::get('/promotions', [PromotionController::class, 'index']);
    Route::post('/promotions', [PromotionController::class, 'store']);
    Route::patch('/promotions/{promotion}', [PromotionController::class, 'update']);
    Route::delete('/promotions/{promotion}', [PromotionController::class, 'destroy']);
    Route::get('/vouchers', [VoucherController::class, 'index']);
    Route::post('/vouchers', [VoucherController::class, 'store']);
    Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy']);

    Route::get('/reports/profit', [ReportController::class, 'profit']);
    Route::get('/expenses', [ExpenseController::class, 'index']);
    Route::post('/expenses', [ExpenseController::class, 'store']);
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);

    Route::get('/sales', [SaleController::class, 'index']);
    Route::post('/sales/quote', [SaleController::class, 'quote'])->middleware('throttle:120,1');
    Route::post('/sales', [SaleController::class, 'store']);
    Route::get('/sales/{sale}', [SaleController::class, 'show']);
    Route::post('/sales/{sale}/void', [SaleController::class, 'void'])->middleware('throttle:10,1');
    Route::post('/sales/{sale}/refunds', [SaleController::class, 'refund'])->middleware('throttle:20,1');
});
