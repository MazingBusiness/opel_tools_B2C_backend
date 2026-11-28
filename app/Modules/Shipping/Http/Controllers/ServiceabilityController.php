<?php

namespace App\Modules\Shipping\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shipping\Services\PincodeServiceability;
use Illuminate\Http\JsonResponse;

class ServiceabilityController extends Controller
{
    public function show(string $pincode, PincodeServiceability $serviceability): JsonResponse
    {
        if (preg_match('/^[1-9][0-9]{5}$/', $pincode) !== 1) {
            return response()->json(['message' => 'Enter a valid 6-digit pincode.'], 422);
        }

        return response()->json(['data' => $serviceability->check($pincode)->toArray()]);
    }
}
