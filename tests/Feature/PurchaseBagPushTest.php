<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Auth\Models\User;
use App\Modules\Fulfilment\Jobs\PushPurchaseBagToB2b;
use App\Modules\Fulfilment\Models\SubOrder;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseBagPushTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'b2b_api.token' => 'test-b2b-token',
            'b2b_api.base_url' => 'https://b2b.test/api/b2c',
        ]);
        $admin = Admin::factory()->super()->create();
        $this->adminToken = $admin->createToken('admin', ['admin'])->plainTextToken;
    }

    private function createOrder(string $partNo, int $qty, string $customerName = 'ABC Traders', ?Carbon $createdAt = null): array
    {
        $user = User::factory()->create();
        $order = Order::query()->create([
            'user_id' => $user->id,
            'number' => 'OPL-261202-'.strtoupper(Str::random(5)),
            'status' => 'processing',
            'shipping_name' => $customerName,
            'shipping_phone' => '919876543210',
            'shipping_line1' => '1 Street',
            'shipping_city' => 'Kolkata',
            'shipping_state' => 'West Bengal',
            'shipping_pincode' => '700001',
            'item_count' => $qty,
            'subtotal' => 100 * $qty,
            'shipping_fee' => 0,
            'grand_total' => 100 * $qty,
            'currency' => 'INR',
            'payment_method' => 'cod',
            'payment_status' => 'unpaid',
        ]);
        if ($createdAt !== null) {
            Order::query()->whereKey($order->id)->update(['created_at' => $createdAt]);
            $order->refresh();
        }
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => 1,
            'variant_id' => 1,
            'part_no' => $partNo,
            'title' => 'Test Part',
            'unit_price' => 100,
            'qty' => $qty,
            'line_total' => 100 * $qty,
        ]);

        return [$order, $item];
    }

    public function test_allocating_across_three_warehouses_sends_three_purchase_bag_calls(): void
    {
        $createdAt = Carbon::parse('2026-12-02 10:00:00', 'UTC'); // 2026-12-02 15:30 IST
        [$order, $item] = $this->createOrder('MZ11018', 15, 'ABC Traders', $createdAt);

        $captured = [];
        Http::fake(function (Request $request) use (&$captured) {
            if (str_ends_with($request->url(), '/purchase-bag')) {
                $captured[] = [
                    'auth' => $request->header('Authorization')[0] ?? null,
                    'data' => $request->data(),
                ];

                return Http::response([
                    'res' => true,
                    'msg' => 'B2C Purchase Bag request saved successfully.',
                    'data' => $request->data(),
                ], 200);
            }

            return Http::response(['success' => false], 500);
        });

        $this->withToken($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
                'expected_version' => 0,
                'lines' => [[
                    'order_item_id' => $item->id,
                    'branches' => ['KOLKATA' => 6, 'DELHI' => 5, 'MUMBAI' => 4],
                ]],
            ])
            ->assertOk();

        $this->assertCount(3, $captured);

        $byBranch = [];
        foreach ($captured as $call) {
            $this->assertSame('Bearer test-b2b-token', $call['auth']);
            $byBranch[$call['data']['branch']] = $call['data'];
        }

        $subs = SubOrder::query()->where('order_id', $order->id)->get()->keyBy('branch');

        $this->assertSame([
            'branch' => 'Kolkata',
            'order_date' => '2026-12-02',
            'order_no' => $subs['KOLKATA']->number,
            'part_no' => 'MZ11018',
            'customer_name' => 'ABC Traders',
            'order_qty' => 6,
            'pending_order_qty' => 6,
        ], $byBranch['Kolkata']);

        $this->assertSame([
            'branch' => 'Delhi',
            'order_date' => '2026-12-02',
            'order_no' => $subs['DELHI']->number,
            'part_no' => 'MZ11018',
            'customer_name' => 'ABC Traders',
            'order_qty' => 5,
            'pending_order_qty' => 5,
        ], $byBranch['Delhi']);

        $this->assertSame([
            'branch' => 'Mumbai',
            'order_date' => '2026-12-02',
            'order_no' => $subs['MUMBAI']->number,
            'part_no' => 'MZ11018',
            'customer_name' => 'ABC Traders',
            'order_qty' => 4,
            'pending_order_qty' => 4,
        ], $byBranch['Mumbai']);
    }

    public function test_pending_order_qty_includes_prior_unchallaned_b2c_sub_orders_for_same_part_and_branch(): void
    {
        // Existing order with 10 allocated to Kolkata: 3 challaned, 1 cancelled => 6 still pending
        [$priorOrder, $priorItem] = $this->createOrder('MZ11018', 10, 'Earlier Buyer');
        $priorSub = SubOrder::query()->create([
            'order_id' => $priorOrder->id,
            'branch' => 'KOLKATA',
            'number' => 'SO/KOL/000099/26-27',
        ]);
        $priorSub->items()->create([
            'order_item_id' => $priorItem->id,
            'part_no' => 'MZ11018',
            'qty' => 10,
            'qty_challaned' => 3,
            'qty_cancelled' => 1,
        ]);

        // New order allocates 9 more to Kolkata => pending_order_qty should be 6 + 9 = 15
        [$order, $item] = $this->createOrder('MZ11018', 9, 'Second Buyer');

        $payload = null;
        Http::fake(function (Request $request) use (&$payload) {
            if (str_ends_with($request->url(), '/purchase-bag')) {
                $payload = $request->data();

                return Http::response(['res' => true, 'msg' => 'Saved'], 200);
            }

            return Http::response(['success' => false], 500);
        });

        $this->withToken($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
                'expected_version' => 0,
                'lines' => [[
                    'order_item_id' => $item->id,
                    'branches' => ['KOLKATA' => 9],
                ]],
            ])
            ->assertOk();

        $this->assertNotNull($payload);
        $this->assertSame('Kolkata', $payload['branch']);
        $this->assertSame(9, $payload['order_qty']);
        $this->assertSame(15, $payload['pending_order_qty']);
    }

    public function test_401_or_422_from_b2b_does_not_fail_allocation(): void
    {
        [$order, $item] = $this->createOrder('MZ99999', 2, 'Buyer');

        Http::fake([
            'https://b2b.test/api/b2c/purchase-bag' => Http::response([
                'res' => false,
                'msg' => 'Invalid B2C API token.',
            ], 401),
            '*' => Http::response(['success' => false], 500),
        ]);

        $this->withToken($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
                'expected_version' => 0,
                'lines' => [[
                    'order_item_id' => $item->id,
                    'branches' => ['KOLKATA' => 2],
                ]],
            ])
            ->assertOk();

        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/purchase-bag'));
    }

    public function test_skips_http_call_when_b2b_token_is_not_configured(): void
    {
        config(['b2b_api.token' => '']);
        [$order, $item] = $this->createOrder('MZ11018', 2);

        $sub = SubOrder::query()->create([
            'order_id' => $order->id,
            'branch' => 'KOLKATA',
            'number' => 'SO/KOL/000010/26-27',
        ]);
        $subItem = $sub->items()->create([
            'order_item_id' => $item->id,
            'part_no' => 'MZ11018',
            'qty' => 2,
        ]);

        Http::fake();

        (new PushPurchaseBagToB2b($subItem->id, 2))->handle();

        Http::assertNothingSent();
    }
}
