<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\ZohoPaymentToken;
use App\Modules\Order\Services\ZohoPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ZohoPaymentTokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zoho_payments.account_id' => 'acct_test',
            'zoho_payments.client_id' => 'client_test',
            'zoho_payments.client_secret' => 'secret_test',
            'zoho_payments.accounts_base' => 'https://accounts.zoho.in',
            'zoho_payments.api_base' => 'https://payments.zoho.in/api/v1',
        ]);
    }

    private function makeOrder(): Order
    {
        $user = User::factory()->create();

        return Order::query()->create([
            'user_id' => $user->id,
            'number' => 'OPL-261202-TEST1',
            'status' => 'pending_payment',
            'shipping_name' => 'Test User',
            'shipping_phone' => '919876543210',
            'shipping_line1' => '1 Street',
            'shipping_city' => 'Pune',
            'shipping_state' => 'Maharashtra',
            'shipping_pincode' => '411001',
            'item_count' => 1,
            'subtotal' => 100.00,
            'shipping_fee' => 0,
            'grand_total' => 100.00,
            'currency' => 'INR',
            'payment_method' => 'zoho',
            'payment_status' => 'unpaid',
        ]);
    }

    public function test_null_expires_at_triggers_proactive_refresh_and_normalizes_millisecond_ttl(): void
    {
        $this->travelTo(now()->startOfSecond());

        $token = ZohoPaymentToken::query()->create([
            'access_token' => 'old_token',
            'refresh_token' => 'ref_123',
            'expires_at' => null,
        ]);

        Http::fake([
            'https://accounts.zoho.in/oauth/v2/token' => Http::response([
                'access_token' => 'fresh_token',
                'expires_in' => 3600000, // milliseconds from Zoho
            ], 200),
        ]);

        $service = app(ZohoPaymentService::class);
        $result = $service->accessTokenOrAuth();

        $this->assertSame(['access_token' => 'fresh_token'], $result);
        $token->refresh();
        $this->assertSame('fresh_token', $token->access_token);
        $this->assertSame('ref_123', $token->refresh_token);
        $this->assertSame(now()->addSeconds(3600)->timestamp, $token->expires_at->timestamp);
    }

    public function test_expiring_within_five_minutes_triggers_proactive_refresh(): void
    {
        $this->travelTo(now()->startOfSecond());

        ZohoPaymentToken::query()->create([
            'access_token' => 'expiring_token',
            'refresh_token' => 'ref_123',
            'expires_at' => now()->addMinutes(4),
        ]);

        Http::fake([
            'https://accounts.zoho.in/oauth/v2/token' => Http::response([
                'access_token' => 'renewed_token',
                'expires_in_sec' => 3600,
            ], 200),
        ]);

        $result = app(ZohoPaymentService::class)->accessTokenOrAuth();

        $this->assertSame(['access_token' => 'renewed_token'], $result);
        Http::assertSentCount(1);
    }

    public function test_create_payment_link_refreshes_and_retries_once_on_401(): void
    {
        $token = ZohoPaymentToken::query()->create([
            'access_token' => 'stale_token',
            'refresh_token' => 'ref_123',
            // Simulates a stale future expires_at already in prod DB
            'expires_at' => now()->addDays(10),
        ]);

        Http::fake([
            'https://payments.zoho.in/api/v1/paymentlinks*' => Http::sequence()
                ->push(['message' => 'Not An Authorized User'], 401)
                ->push([
                    'payment_links' => [
                        'url' => 'https://payments.zoho.in/pay/pl_123',
                        'payment_link_id' => 'pl_123',
                    ],
                ], 200),
            'https://accounts.zoho.in/oauth/v2/token' => Http::response([
                'access_token' => 'new_token',
                'expires_in' => 3600,
            ], 200),
        ]);

        $link = app(ZohoPaymentService::class)->createPaymentLink($this->makeOrder(), [
            'email' => 'buyer@example.com',
            'phone' => '919876543210',
        ]);

        $this->assertSame('https://payments.zoho.in/pay/pl_123', $link['url']);
        $this->assertSame('pl_123', $link['payment_link_id']);

        $token->refresh();
        $this->assertSame('new_token', $token->access_token);
        $this->assertTrue($token->expires_at->lessThanOrEqualTo(now()->addSeconds(3601)));

        Http::assertSent(fn (Request $req) => str_contains($req->url(), '/paymentlinks')
            && $req->header('Authorization')[0] === 'Zoho-oauthtoken new_token');
    }

    public function test_create_payment_link_retries_on_400_not_authorized_message(): void
    {
        ZohoPaymentToken::query()->create([
            'access_token' => 'stale_token',
            'refresh_token' => 'ref_123',
            'expires_at' => now()->addMinutes(30),
        ]);

        Http::fake([
            'https://payments.zoho.in/api/v1/paymentlinks*' => Http::sequence()
                ->push(['message' => 'Not An Authorized User'], 400)
                ->push([
                    'payment_links' => [
                        'url' => 'https://payments.zoho.in/pay/pl_456',
                        'payment_link_id' => 'pl_456',
                    ],
                ], 200),
            'https://accounts.zoho.in/oauth/v2/token' => Http::response([
                'access_token' => 'new_token_2',
                'expires_in' => 3600,
            ], 200),
        ]);

        $link = app(ZohoPaymentService::class)->createPaymentLink($this->makeOrder());

        $this->assertSame('pl_456', $link['payment_link_id']);
    }

    public function test_create_payment_link_does_not_refresh_on_non_auth_400(): void
    {
        ZohoPaymentToken::query()->create([
            'access_token' => 'valid_token',
            'refresh_token' => 'ref_123',
            'expires_at' => now()->addMinutes(30),
        ]);

        Http::fake([
            'https://payments.zoho.in/api/v1/paymentlinks*' => Http::response([
                'message' => 'Invalid phone number',
            ], 400),
            'https://accounts.zoho.in/oauth/v2/token' => Http::response([
                'access_token' => 'should_not_be_used',
                'expires_in' => 3600,
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid phone number');

        try {
            app(ZohoPaymentService::class)->createPaymentLink($this->makeOrder());
        } finally {
            Http::assertNotSent(fn (Request $req) => str_contains($req->url(), '/oauth/v2/token'));
        }
    }

    public function test_fetch_payment_link_refreshes_and_retries_once_on_401(): void
    {
        ZohoPaymentToken::query()->create([
            'access_token' => 'stale_token',
            'refresh_token' => 'ref_123',
            'expires_at' => now()->addMinutes(30),
        ]);

        Http::fake([
            'https://payments.zoho.in/api/v1/paymentlinks/pl_789*' => Http::sequence()
                ->push(['message' => 'Not An Authorized User'], 401)
                ->push([
                    'payment_links' => [
                        'status' => 'paid',
                        'payment_id' => 'pay_999',
                    ],
                ], 200),
            'https://accounts.zoho.in/oauth/v2/token' => Http::response([
                'access_token' => 'fresh_fetch_token',
                'expires_in' => 3600,
            ], 200),
        ]);

        $result = app(ZohoPaymentService::class)->fetchPaymentLink('pl_789');

        $this->assertNotNull($result);
        $this->assertSame('paid', $result['status']);
        $this->assertSame('pay_999', $result['payment_id']);
    }
}
