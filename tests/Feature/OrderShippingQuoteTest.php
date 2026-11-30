<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Auth\Models\User;
use App\Modules\Fulfilment\Models\SubOrder;
use App\Modules\Fulfilment\Models\SubOrderItem;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Shipping\Models\OrderShippingQuote;
use App\Modules\Shipping\Services\DelhiveryClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderShippingQuoteTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'dlv.test/api/kinko/v1/invoice/charges/.json*';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DelhiveryClient::class, new DelhiveryClient);
        $this->token = Admin::factory()->super()->create(['name' => 'Ops'])->createToken('opel-b2c-admin', ['admin'])->plainTextToken;
    }

    private function fakeCharges(): void
    {
        $body = json_decode((string) file_get_contents(base_path('tests/Fixtures/delhivery/charges_surface_cod.json')), true);
        Http::fake([self::URL => Http::response($body)]);
    }

    private function order(string $method = 'cod', array $lines = [[2, 1000], [1, 500]]): Order
    {
        $order = Order::query()->create([
            'user_id' => User::factory()->create()->id,
            'number' => 'OPL-SHIP'.random_int(1000, 9999),
            'status' => 'processing',
            'shipping_name' => 'A', 'shipping_phone' => '919876543210', 'shipping_line1' => '1 St',
            'shipping_city' => 'Delhi', 'shipping_state' => 'Delhi', 'shipping_pincode' => '110017',
            'item_count' => count($lines), 'subtotal' => 2500, 'shipping_fee' => 0, 'grand_total' => 2500,
            'currency' => 'INR', 'payment_method' => $method, 'payment_status' => $method === 'cod' ? 'unpaid' : 'paid',
        ]);
        foreach ($lines as $i => [$qty, $price]) {
            OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => 1, 'part_no' => 'P'.$i, 'title' => 'Part '.$i,
                'unit_price' => $price, 'qty' => $qty, 'line_total' => $price * $qty,
            ]);
        }

        return $order->refresh();
    }

    private function split(Order $order, string $branch, int $itemIndex, int $qty, int $cancelled = 0): void
    {
        $item = $order->items()->orderBy('id')->get()[$itemIndex];
        $sub = SubOrder::query()->firstOrCreate(
            ['order_id' => $order->id, 'branch' => $branch],
            ['number' => 'SO/'.$branch.'/'.$order->id, 'version' => 0],
        );
        SubOrderItem::query()->create([
            'sub_order_id' => $sub->id, 'order_item_id' => $item->id, 'part_no' => $item->part_no,
            'qty' => $qty, 'qty_challaned' => 0, 'qty_cancelled' => $cancelled,
        ]);
    }

    private function quote(Order $order, array $body)
    {
        return $this->withToken($this->token)->postJson("/api/v1/admin/orders/{$order->number}/shipping-quotes", $body);
    }

    public function test_quote_uses_order_pincode_and_cod_amount_and_saves_a_row(): void
    {
        $this->fakeCharges();
        $order = $this->order();

        $this->quote($order, ['branch' => 'KOLKATA', 'weight_grams' => 2500, 'mode' => 'surface'])
            ->assertCreated()
            ->assertJsonPath('data.branch', 'KOLKATA')
            ->assertJsonPath('data.origin_pincode', '700001')
            ->assertJsonPath('data.payment_type', 'cod')
            ->assertJsonPath('data.total_amount', 334.47)
            ->assertJsonPath('data.admin', 'Ops');

        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $r->hasHeader('Authorization', 'Token test-dlv-token')
                && $q['md'] === 'S' && $q['o_pin'] === '700001' && $q['d_pin'] === '110017'
                && $q['cgm'] === '2500' && $q['pt'] === 'COD' && (float) $q['cod'] === 2500.0;
        });
        $this->assertSame(1, OrderShippingQuote::query()->where('order_id', $order->id)->count());
        $this->assertSame('2500.00', (string) $order->fresh()->grand_total);
    }

    public function test_prepaid_express_sends_no_cod_amount(): void
    {
        $this->fakeCharges();
        $order = $this->order('zoho');

        $this->quote($order, ['branch' => 'DELHI', 'weight_grams' => 800, 'mode' => 'express'])
            ->assertCreated()->assertJsonPath('data.payment_type', 'prepaid')->assertJsonPath('data.cod_amount', 0);

        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['md'] === 'E' && $q['pt'] === 'Pre-paid' && ! isset($q['cod']) && $q['o_pin'] === '110001';
        });
    }

    public function test_volumetric_weight_wins_when_box_is_bulky(): void
    {
        $this->fakeCharges();
        $order = $this->order();

        // 50 × 40 × 30 cm ÷ 5 = 12000 g, above the 2000 g typed.
        $this->quote($order, ['branch' => 'KOLKATA', 'weight_grams' => 2000, 'mode' => 'surface', 'length_cm' => 50, 'breadth_cm' => 40, 'height_cm' => 30])
            ->assertCreated()->assertJsonPath('data.weight_grams', 2000)->assertJsonPath('data.chargeable_grams', 12000);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'cgm=12000'));
    }

    public function test_split_order_only_offers_its_warehouses_and_uses_each_share_as_cod(): void
    {
        $this->fakeCharges();
        $order = $this->order();
        $this->split($order, 'KOLKATA', 0, 2, 1); // 1 open × 1000
        $this->split($order, 'MUMBAI', 1, 1);     // 1 × 500

        $this->withToken($this->token)->getJson("/api/v1/admin/orders/{$order->number}/shipping-quotes")
            ->assertOk()->assertJsonCount(2, 'branches')
            ->assertJsonPath('branches.0.code', 'KOLKATA')->assertJsonPath('branches.0.value', 1000)
            ->assertJsonPath('branches.0.pincode_placeholder', true)
            ->assertJsonPath('branches.1.code', 'MUMBAI')->assertJsonPath('branches.1.value', 500);

        $this->quote($order, ['branch' => 'DELHI', 'weight_grams' => 500, 'mode' => 'surface'])->assertStatus(422);
        $this->quote($order, ['branch' => 'MUMBAI', 'weight_grams' => 500, 'mode' => 'surface'])
            ->assertCreated()->assertJsonPath('data.cod_amount', 500)->assertJsonPath('data.origin_pincode', '400001');
    }

    public function test_requoting_keeps_earlier_quotes(): void
    {
        $this->fakeCharges();
        $order = $this->order();
        $this->quote($order, ['branch' => 'KOLKATA', 'weight_grams' => 2500, 'mode' => 'surface'])->assertCreated();
        $this->quote($order, ['branch' => 'KOLKATA', 'weight_grams' => 3000, 'mode' => 'surface'])->assertCreated();

        $this->withToken($this->token)->getJson("/api/v1/admin/orders/{$order->number}/shipping-quotes")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.weight_grams', 3000);
    }

    public function test_delhivery_failure_saves_nothing(): void
    {
        Http::fake([self::URL => Http::response('bad gateway', 502)]);
        $order = $this->order();

        $this->quote($order, ['branch' => 'KOLKATA', 'weight_grams' => 2500, 'mode' => 'surface'])->assertStatus(502);
        $this->assertSame(0, OrderShippingQuote::query()->count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badInputs(): array
    {
        return [
            'zero grams' => [['branch' => 'KOLKATA', 'weight_grams' => 0, 'mode' => 'surface']],
            'over 50 kg' => [['branch' => 'KOLKATA', 'weight_grams' => 50001, 'mode' => 'surface']],
            'unknown branch' => [['branch' => 'PUNE', 'weight_grams' => 500, 'mode' => 'surface']],
            'unknown mode' => [['branch' => 'KOLKATA', 'weight_grams' => 500, 'mode' => 'air']],
            'partial box' => [['branch' => 'KOLKATA', 'weight_grams' => 500, 'mode' => 'surface', 'length_cm' => 20]],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('badInputs')]
    public function test_bad_input_is_rejected_without_calling_delhivery(array $body): void
    {
        Http::fake();
        $this->quote($this->order(), $body)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_requires_admin(): void
    {
        Http::fake();
        $order = $this->order();

        $this->postJson("/api/v1/admin/orders/{$order->number}/shipping-quotes", ['branch' => 'KOLKATA', 'weight_grams' => 500, 'mode' => 'surface'])
            ->assertUnauthorized();
        Http::assertNothingSent();
    }
}
