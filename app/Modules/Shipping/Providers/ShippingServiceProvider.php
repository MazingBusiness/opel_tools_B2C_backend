<?php

namespace App\Modules\Shipping\Providers;

use App\Modules\Shipping\Console\PollTrackingCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class ShippingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Public endpoint backed by Delhivery's quota: keep it per-IP.
        RateLimiter::for('serviceability', fn (Request $request) => Limit::perMinute(20)->by((string) $request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([PollTrackingCommand::class]);
        }
    }
}
