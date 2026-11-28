<?php

namespace Tests;

use App\Modules\Shipping\Services\DelhiveryClient;
use App\Modules\Shipping\Support\Serviceability;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // No test may reach a real API (B2B, Zoho, ...); unfaked calls throw.
        Http::preventStrayRequests();
        // Every pincode is deliverable unless a test swaps in the real client.
        $this->app->instance(DelhiveryClient::class, new class extends DelhiveryClient
        {
            public function pincode(string $pincode): Serviceability
            {
                return new Serviceability($pincode, Serviceability::SERVICEABLE, prepaid: true, cod: true);
            }
        });
    }
}
