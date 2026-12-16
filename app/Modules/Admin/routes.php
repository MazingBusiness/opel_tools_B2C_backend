<?php

use App\Modules\Admin\Http\Controllers\AdminAccountController;
use App\Modules\Admin\Http\Controllers\AdminAuthController;
use App\Modules\Admin\Http\Controllers\AdminCatalogController;
use App\Modules\Admin\Http\Controllers\AdminHomeController;
use App\Modules\Admin\Http\Controllers\AdminOfferController;
use App\Modules\Admin\Http\Controllers\AdminOrderController;
use App\Modules\Admin\Http\Controllers\AdminOrderShippingQuoteController;
use App\Modules\Admin\Http\Controllers\AdminSeoController;
use App\Modules\Admin\Http\Controllers\AdminUserController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/auth')->group(function (): void {
    Route::post('/login', [AdminAuthController::class, 'login'])
        ->middleware('throttle:admin-login');

    Route::middleware(['auth:sanctum', 'admin'])->group(function (): void {
        Route::get('/me', [AdminAuthController::class, 'me']);
        Route::patch('/profile', [AdminAuthController::class, 'updateProfile']);
        Route::put('/password', [AdminAuthController::class, 'updatePassword'])
            ->middleware('throttle:admin-password-change');
        Route::post('/logout', [AdminAuthController::class, 'logout']);
    });
});

// Admin Users v0: shoppers only (staff ids 404).
Route::prefix('admin/users')->middleware(['auth:sanctum', 'admin', 'admin.module:users'])->group(function (): void {
    Route::get('/', [AdminUserController::class, 'index']);
    Route::get('/{id}', [AdminUserController::class, 'show'])->whereNumber('id');
    Route::post('/{id}/deactivate', [AdminUserController::class, 'deactivate'])->whereNumber('id');
    Route::post('/{id}/activate', [AdminUserController::class, 'activate'])->whereNumber('id');
});

// Admin Orders v0: lookup by order number. User-scoped list via ?user_id= only.
Route::prefix('admin/orders')->middleware(['auth:sanctum', 'admin', 'admin.module:orders'])->group(function (): void {
    Route::get('/', [AdminOrderController::class, 'index']);
    Route::get('/{number}', [AdminOrderController::class, 'show'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+');
    Route::patch('/{number}/fulfilment', [AdminOrderController::class, 'updateFulfilment'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+');
    Route::post('/{number}/cod-collected', [AdminOrderController::class, 'markCodCollected'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+');
    Route::patch('/{number}/payment-notes', [AdminOrderController::class, 'updatePaymentNotes'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+');
    Route::post('/{number}/serviceability-check', [AdminOrderController::class, 'checkServiceability'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+')
        ->middleware('throttle:30,1');
    Route::get('/{number}/shipping-quotes', [AdminOrderShippingQuoteController::class, 'index'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+');
    Route::post('/{number}/shipping-quotes', [AdminOrderShippingQuoteController::class, 'store'])
        ->where('number', 'OPL-[A-Za-z0-9\-]+')
        ->middleware('throttle:30,1');
});

// Admin SEO v0: targets = page | product | category_group | category.
Route::prefix('admin/seo')->middleware(['auth:sanctum', 'admin', 'admin.module:seo'])->group(function (): void {
    Route::get('/targets', [AdminSeoController::class, 'targets']);
    Route::get('/{type}/{key}', [AdminSeoController::class, 'show'])
        ->whereIn('type', ['page', 'product', 'category_group', 'category'])
        ->where('key', '[A-Za-z0-9_\-]{1,64}');
    Route::put('/{type}/{key}', [AdminSeoController::class, 'update'])
        ->whereIn('type', ['page', 'product', 'category_group', 'category'])
        ->where('key', '[A-Za-z0-9_\-]{1,64}');
});

// Admin Catalog v0: B2B base vs overrides. Saves are version-guarded (409 on conflict).
Route::prefix('admin/catalog')->middleware(['auth:sanctum', 'admin', 'admin.module:catalog'])->group(function (): void {
    Route::get('/products/export', [AdminCatalogController::class, 'exportProducts']);
    Route::get('/products/export/options', [AdminCatalogController::class, 'exportOptions']);
    Route::post('/products/import', [AdminCatalogController::class, 'importProducts']);
    Route::get('/{entity}', [AdminCatalogController::class, 'index'])
        ->whereIn('entity', ['groups', 'categories', 'products']);
    Route::get('/{entity}/{id}', [AdminCatalogController::class, 'show'])
        ->whereIn('entity', ['groups', 'categories', 'products', 'variants'])
        ->whereNumber('id');
    Route::put('/{entity}/{id}', [AdminCatalogController::class, 'update'])
        ->whereIn('entity', ['groups', 'categories', 'products', 'variants'])
        ->whereNumber('id');
    Route::post('/{entity}/{id}/reset', [AdminCatalogController::class, 'reset'])
        ->whereIn('entity', ['groups', 'categories', 'products', 'variants'])
        ->whereNumber('id');
});

// Admin Homepage v0: one layout, whole-layout saves, version-guarded (409 on conflict).
Route::prefix('admin/home')->middleware(['auth:sanctum', 'admin', 'admin.module:homepage'])->group(function (): void {
    Route::get('/', [AdminHomeController::class, 'show']);
    Route::put('/', [AdminHomeController::class, 'update']);
    Route::get('/lookup', [AdminHomeController::class, 'lookup']);
});

// Admin Offers: whole-record saves, version-guarded (409); editing a live offer's pricing needs confirm_live.
Route::prefix('admin/offers')->middleware(['auth:sanctum', 'admin', 'admin.module:offers'])->group(function (): void {
    Route::get('/', [AdminOfferController::class, 'index']);
    Route::post('/', [AdminOfferController::class, 'store']);
    Route::get('/lookup', [AdminOfferController::class, 'lookup']);
    Route::post('/preview', [AdminOfferController::class, 'preview']);
    Route::get('/{id}', [AdminOfferController::class, 'show'])->whereNumber('id');
    Route::put('/{id}', [AdminOfferController::class, 'update'])->whereNumber('id');
    Route::post('/{id}/duplicate', [AdminOfferController::class, 'duplicate'])->whereNumber('id');
    Route::post('/{id}/activate', [AdminOfferController::class, 'activate'])->whereNumber('id');
    Route::post('/{id}/pause', [AdminOfferController::class, 'pause'])->whereNumber('id');
    Route::post('/{id}/resume', [AdminOfferController::class, 'resume'])->whereNumber('id');
    Route::post('/{id}/end', [AdminOfferController::class, 'end'])->whereNumber('id');
});

// Sub-admin management: super admin only.
Route::prefix('admin/admins')->middleware(['auth:sanctum', 'admin', 'admin.super'])->group(function (): void {
    Route::get('/', [AdminAccountController::class, 'index']);
    Route::post('/', [AdminAccountController::class, 'store']);
    Route::get('/{id}', [AdminAccountController::class, 'show'])->whereNumber('id');
    Route::put('/{id}', [AdminAccountController::class, 'update'])->whereNumber('id');
    Route::post('/{id}/reset-password', [AdminAccountController::class, 'resetPassword'])->whereNumber('id');
    Route::post('/{id}/deactivate', [AdminAccountController::class, 'deactivate'])->whereNumber('id');
    Route::post('/{id}/activate', [AdminAccountController::class, 'activate'])->whereNumber('id');
});
