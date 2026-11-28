<?php

use App\Modules\Shipping\Http\Controllers\ServiceabilityController;
use Illuminate\Support\Facades\Route;

Route::get('/serviceability/{pincode}', [ServiceabilityController::class, 'show'])
    ->middleware('throttle:serviceability');
