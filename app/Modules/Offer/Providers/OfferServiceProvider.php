<?php

namespace App\Modules\Offer\Providers;

use App\Modules\Offer\Services\PriceService;
use Illuminate\Support\ServiceProvider;

class OfferServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PriceService::class);
    }
}
