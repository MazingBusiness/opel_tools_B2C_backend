<?php

use App\Modules\Shipping\Http\Controllers\AdminShipmentController;
use App\Modules\Shipping\Http\Controllers\ServiceabilityController;
use Illuminate\Support\Facades\Route;

Route::get('/serviceability/{pincode}', [ServiceabilityController::class, 'show'])
    ->middleware('throttle:serviceability');

// Delhivery shipments: one parcel per invoice, branch-scoped like invoices.
Route::middleware(['auth:sanctum', 'admin', 'admin.module:fulfilment'])->prefix('admin')->group(function (): void {
    Route::get('/invoices/{id}/shipments', [AdminShipmentController::class, 'index'])->whereNumber('id');
    Route::post('/invoices/{id}/shipments', [AdminShipmentController::class, 'store'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('/shipments/{id}/check', [AdminShipmentController::class, 'check'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/shipments/{id}/cancel', [AdminShipmentController::class, 'cancel'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('/shipments/{id}/label', [AdminShipmentController::class, 'label'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('/shipments/{id}/refresh-tracking', [AdminShipmentController::class, 'refreshTracking'])->whereNumber('id')->middleware('throttle:20,1');
    Route::get('/pickup-requests', [AdminShipmentController::class, 'pickups']);
    Route::post('/pickup-requests', [AdminShipmentController::class, 'requestPickup'])->middleware('throttle:10,1');
});
