<?php

namespace Tests\Feature;

use App\Modules\Address\Models\Address;
use App\Modules\Auth\Models\User;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Models\Product;
use App\Modules\Order\Models\Order;
use App\Modules\Shipping\Services\DelhiveryClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Fixtures are real track.delhivery.com responses (Nov 2026), `center` stripped. */
class DelhiveryServiceabilityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'dlv.test/c/api/pin-codes/json/*';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DelhiveryClient::class, new DelhiveryClient);
    }

    private function fixture(string $pincode): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/delhivery/pincode_{$pincode}.json")), true);
    }

    /** @param array<string, string> $pins pincode => fixture name */
    private function fakeDelhivery(array $pins): void
    {
        Http::fake(function (Request $request) use ($pins) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $fixture = $pins[$query['filter_codes'] ?? ''] ?? '999999';

            return Http::response($this->fixture($fixture));
        });
    }

    public function test_serviceable_pincode_returns_flags_and_sends_token_header(): void
    {
        $this->fakeDelhivery(['110017' => '110017']);

        $this->getJson('/api/v1/serviceability/110017')->assertOk()
            ->assertJsonPath('data.status', 'serviceable')
            ->assertJsonPath('data.serviceable', true)
            ->assertJsonPath('data.prepaid', true)
            ->assertJsonPath('data.cod', true)
            ->assertJsonPath('data.oda', false)
            ->assertJsonPath('data.city', 'Delhi')
            ->assertJsonPath('data.state_code', 'DL');

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Token test-dlv-token')
            && str_contains($r->url(), 'filter_codes=110017'));
    }

    public function test_cod_needs_both_cod_and_cash_flags(): void
    {
        $this->fakeDelhivery(['194103' => '194103']);

        $this->getJson('/api/v1/serviceability/194103')->assertOk()
            ->assertJsonPath('data.serviceable', true)
            ->assertJsonPath('data.prepaid', true)
            ->assertJsonPath('data.cod', false);
    }

    public function test_empty_delivery_codes_is_not_serviceable_and_cached(): void
    {
        $this->fakeDelhivery([]);

        $this->getJson('/api/v1/serviceability/999999')->assertOk()
            ->assertJsonPath('data.status', 'not_serviceable')
            ->assertJsonPath('data.serviceable', false);
        $this->getJson('/api/v1/serviceability/999999')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_embargo_remark_is_not_serviceable(): void
    {
        $body = $this->fixture('110017');
        $body['delivery_codes'][0]['postal_code']['remarks'] = 'Embargo';
        Http::fake([self::URL => Http::response($body)]);

        $this->getJson('/api/v1/serviceability/110017')->assertOk()->assertJsonPath('data.serviceable', false);
    }

    public function test_delhivery_errors_are_unknown_and_never_cached(): void
    {
        Log::spy();
        Http::fakeSequence(self::URL)
            ->push('<html>502 Bad Gateway</html>', 502)
            ->pushFailedConnection()
            ->push($this->fixture('110017'));

        $this->getJson('/api/v1/serviceability/110017')->assertOk()
            ->assertJsonPath('data.status', 'unknown')
            ->assertJsonPath('data.serviceable', null);
        $this->getJson('/api/v1/serviceability/110017')->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->getJson('/api/v1/serviceability/110017')->assertOk()->assertJsonPath('data.status', 'serviceable');

        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains((string) $m, 'test-dlv-token')), \Mockery::any()]);
    }

    public function test_missing_token_is_unknown_and_logged_as_error(): void
    {
        config(['services.delhivery.token' => '']);
        Log::spy();
        Http::fake();

        $this->getJson('/api/v1/serviceability/110017')->assertOk()->assertJsonPath('data.status', 'unknown');
        Http::assertNothingSent();
        Log::shouldHaveReceived('error')->once();
    }

    public function test_rejected_token_is_logged_as_error_with_status_only(): void
    {
        Log::spy();
        Http::fake([self::URL => Http::response('Login or API Key Required', 401)]);

        $this->getJson('/api/v1/serviceability/110017')->assertOk()->assertJsonPath('data.status', 'unknown');
        Log::shouldHaveReceived('log')->once()->withArgs(fn ($level, $message, $context) => $level === 'error'
            && $context === ['pincode' => '110017', 'status' => 401]);
    }

    public function test_invalid_pincode_is_rejected_without_calling_delhivery(): void
    {
        Http::fake();

        foreach (['12345', '012345', 'abcdef', '1100171'] as $bad) {
            $this->getJson("/api/v1/serviceability/{$bad}")->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_endpoint_is_rate_limited_per_ip(): void
    {
        $this->fakeDelhivery(['110017' => '110017']);

        for ($i = 0; $i < 20; $i++) {
            $this->getJson('/api/v1/serviceability/110017')->assertOk();
        }
        $this->getJson('/api/v1/serviceability/110017')->assertStatus(429);
    }

    private function cartFor(string $pincode): array
    {
        $user = User::factory()->create();
        $address = Address::query()->create([
            'user_id' => $user->id, 'name' => 'Home', 'phone' => '919876543210', 'line1' => '1 Street',
            'city' => 'City', 'state' => 'State', 'pincode' => $pincode, 'type' => 'home', 'is_default' => true,
        ]);
        $product = Product::factory()->create(['published' => true, 'approved' => true]);
        $product->defaultVariant->update(['unit_price' => 500, 'current_stock' => 10]);
        CartItem::query()->create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $product->defaultVariant->id, 'qty' => 1]);

        return [$user, $address];
    }

    private function placeOrder(User $user, Address $address, string $method)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', ['address_id' => $address->id, 'payment_method' => $method]);
    }

    public function test_order_to_unserviceable_pincode_is_rejected(): void
    {
        $this->fakeDelhivery([]);
        [$user, $address] = $this->cartFor('999999');

        $this->placeOrder($user, $address, 'cod')->assertUnprocessable()->assertJsonPath('reason', 'pincode_not_serviceable');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_cod_order_rejected_where_delhivery_has_no_cod(): void
    {
        $this->fakeDelhivery(['194103' => '194103']);
        [$user, $address] = $this->cartFor('194103');

        $this->placeOrder($user, $address, 'cod')->assertUnprocessable()->assertJsonPath('reason', 'cod_not_available');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_serviceable_cod_order_records_status(): void
    {
        $this->fakeDelhivery(['110017' => '110017']);
        [$user, $address] = $this->cartFor('110017');

        $this->placeOrder($user, $address, 'cod')->assertCreated();
        $this->assertSame('serviceable', Order::query()->value('serviceability_status'));
    }

    public function test_delhivery_down_lets_cod_through_flagged_for_admin(): void
    {
        Http::fake([self::URL => fn () => throw new ConnectionException('timeout')]);
        [$user, $address] = $this->cartFor('110017');

        $this->placeOrder($user, $address, 'cod')->assertCreated();
        $order = Order::query()->firstOrFail();
        $this->assertSame('unknown', $order->serviceability_status);
    }

    public function test_delhivery_down_blocks_online_payment(): void
    {
        Http::fake([self::URL => Http::response('bad gateway', 502)]);
        [$user, $address] = $this->cartFor('110017');

        $this->placeOrder($user, $address, 'zoho')->assertUnprocessable()->assertJsonPath('reason', 'serviceability_unavailable');
        $this->assertSame(0, Order::query()->count());
    }
}
