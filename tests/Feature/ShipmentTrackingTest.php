<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Auth\Models\User;
use App\Modules\Fulfilment\Jobs\PushChallanItemToB2b;
use App\Modules\Fulfilment\Jobs\PushPurchaseBagToB2b;
use App\Modules\Fulfilment\Models\Challan;
use App\Modules\Fulfilment\Models\Invoice;
use App\Modules\Fulfilment\Models\SubOrder;
use App\Modules\Order\Mail\OrderMail;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShipmentEvent;
use App\Modules\Shipping\Services\DelhiveryClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Tracking replies follow Delhivery's documented package shape; none of these calls is live. */
class ShipmentTrackingTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private User $shopper;

    /** @var array<string, list<mixed>> */
    private array $replies = [];

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Bus::fake([PushChallanItemToB2b::class]);
        config([
            'services.delhivery.token' => 'test-token',
            'services.delhivery.base_url' => 'https://dlv.test',
            'branches.KOLKATA.pincode_placeholder' => false,
            'branches.KOLKATA.delhivery_pickup' => 'OPEL Kolkata WH',
            'branches.DELHI.pincode_placeholder' => false,
            'branches.DELHI.delhivery_pickup' => 'OPEL Delhi WH',
        ]);
        $this->app->instance(DelhiveryClient::class, new DelhiveryClient);
        $this->token = Admin::factory()->super()->create()->createToken('admin', ['admin'])->plainTextToken;
        $this->shopper = User::factory()->create(['email' => 'buyer@example.com']);

        Http::fake(function (Request $r) {
            if (! str_starts_with($r->url(), 'https://dlv.test')) {
                return Http::response(['success' => false], 500);
            }
            $this->sent[] = $r;
            $path = parse_url($r->url(), PHP_URL_PATH);
            $this->replies[$path] ??= [];
            $reply = array_shift($this->replies[$path]) ?? throw new \LogicException("Unexpected Delhivery call {$path}");
            if ($reply instanceof \Closure) {
                $reply = $reply();
            }
            [$status, $body] = isset($reply[0]) && is_int($reply[0]) ? $reply : [200, $reply];

            return Http::response($body, $status);
        });
    }

    private function reply(string $path, mixed ...$replies): void
    {
        $this->replies[$path] = [...($this->replies[$path] ?? []), ...$replies];
    }

    private function api(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token);
    }

    private function shopperApi(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->shopper->createToken('opel-b2c')->plainTextToken);
    }

    /** @return array{order: Order, invoice: int, waybill: string, shipment: array<string, mixed>} */
    private function booked(string $payment = 'zoho', float $price = 1180, int $qty = 1, int $challanQty = 0): array
    {
        $challanQty = $challanQty > 0 ? $challanQty : $qty;
        $line = $price * $qty;
        $order = Order::query()->create([
            'user_id' => $this->shopper->id, 'number' => 'OPL-'.Str::upper(Str::random(8)), 'status' => 'processing',
            'approval_status' => null,
            'shipping_name' => 'Asha Roy', 'shipping_phone' => '+91 98765 43210', 'shipping_line1' => '1 Park St',
            'shipping_city' => 'Kolkata', 'shipping_state' => 'West Bengal', 'shipping_pincode' => '700016',
            'item_count' => $qty, 'subtotal' => $line, 'shipping_fee' => 0, 'grand_total' => $line,
            'currency' => 'INR', 'payment_method' => $payment, 'payment_status' => $payment === 'cod' ? 'pending' : 'paid',
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => 1, 'part_no' => 'MZ1', 'title' => 'Air Blower', 'unit_price' => $price,
            'gst_rate' => 18, 'hsn' => '8467', 'qty' => $qty, 'line_total' => $line,
        ]);
        $this->api()->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
            'expected_version' => $order->fresh()->allocation_version,
            'lines' => [['order_item_id' => $item->id, 'branches' => ['KOLKATA' => $qty]]],
        ])->assertOk();
        $sub = SubOrder::query()->where('order_id', $order->id)->firstOrFail();
        $this->api()->postJson("/api/v1/admin/sub-orders/{$sub->id}/challans", [
            'expected_version' => $sub->version,
            'lines' => $sub->items->map(fn ($i) => ['sub_order_item_id' => $i->id, 'qty' => $challanQty])->all(),
        ])->assertOk();
        $challan = Challan::query()->where('order_id', $order->id)->value('id');
        $invoiceId = (int) $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => [$challan]])->assertCreated()->json('invoice.id');

        $waybill = '76645'.substr(str_shuffle('0123456789'), 0, 8);
        $this->reply('/api/cmu/create.json', [
            'success' => true, 'rmk' => '', 'packages' => [['status' => 'Success', 'waybill' => $waybill, 'refnum' => 'X', 'remarks' => ['']]],
        ]);
        $shipment = $this->api()->postJson("/api/v1/admin/invoices/{$invoiceId}/shipments", [
            'mode' => 'surface', 'weight_grams' => 1500, 'length_cm' => 30, 'breadth_cm' => 20, 'height_cm' => 15,
        ])->assertCreated()->json('data');

        return ['order' => $order->fresh(), 'invoice' => $invoiceId, 'waybill' => $waybill, 'shipment' => $shipment];
    }

    /** @param  list<array<string, mixed>>  $scans */
    private function packet(string $awb, string $type, string $status, array $scans = [], ?string $expected = '2026-12-05', string $location = 'Delhi', string $at = '2026-11-30 15:10:00'): array
    {
        return ['ShipmentData' => [[
            'Shipment' => [
                'AWB' => $awb,
                'Status' => [
                    'Status' => $status,
                    'StatusType' => $type,
                    'StatusDateTime' => $at,
                    'StatusLocation' => $location,
                    'Instructions' => '',
                ],
                'Scans' => $scans,
                'ExpectedDeliveryDate' => $expected,
            ],
        ]]];
    }

    private function scan(string $scan, string $type, string $at, string $location = 'Delhi Hub'): array
    {
        return ['ScanDetail' => [
            'Scan' => $scan, 'ScanType' => $type, 'ScanDateTime' => $at, 'ScannedLocation' => $location, 'Instructions' => '',
        ]];
    }

    private function refresh(int $id)
    {
        return $this->api()->postJson("/api/v1/admin/shipments/{$id}/refresh-tracking");
    }

    public function test_booking_does_not_mark_the_order_shipped(): void
    {
        $booked = $this->booked();
        $this->assertSame('processing', $booked['order']->fresh()->status);
        $this->assertSame(Shipment::TRACK_BOOKED, $booked['shipment']['tracking_status']);
        $this->assertSame('booked', Shipment::query()->find($booked['shipment']['id'])->tracking_status);
    }

    public function test_first_pickup_scan_marks_the_order_shipped_even_if_qty_is_unchallaned(): void
    {
        $booked = $this->booked(qty: 2, challanQty: 1);
        $this->assertNotNull($booked['order']->fresh()->approval_status);
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
        ]));

        $this->refresh($booked['shipment']['id'])->assertOk()
            ->assertJsonPath('data.tracking_status', 'picked_up')
            ->assertJsonPath('data.expected_delivery_date', '2026-12-05')
            ->assertJsonPath('data.location', 'Delhi')
            ->assertJsonPath('data.events.0.scan', 'Picked Up');

        $order = $booked['order']->fresh();
        $this->assertSame('shipped', $order->status);
        $shipped = collect($order->timeline)->firstWhere('key', 'shipped');
        $this->assertTrue($shipped['done']);
        $this->assertArrayNotHasKey('note', $shipped);
        Mail::assertSent(OrderMail::class, fn (OrderMail $m) => $m->event === OrderMail::SHIPPED && $m->order->is($order));
    }

    public function test_delivered_waits_until_every_awb_is_delivered_and_nothing_is_unchallaned(): void
    {
        $booked = $this->booked(qty: 2, challanQty: 1);
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'DL', 'Delivered', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
            $this->scan('Delivered', 'DL', '2026-12-02 11:00:00', 'Kolkata'),
        ], location: 'Kolkata', at: '2026-12-02 11:00:00'));
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'delivered');
        $this->assertSame('shipped', $booked['order']->fresh()->status);

        $sub = SubOrder::query()->where('order_id', $booked['order']->id)->firstOrFail();
        $open = $sub->items()->get()->first(fn ($i) => $i->qty > $i->qty_challaned + $i->qty_cancelled);
        $this->api()->postJson("/api/v1/admin/sub-orders/{$sub->id}/challans", [
            'expected_version' => $sub->fresh()->version,
            'lines' => [['sub_order_item_id' => $open->id, 'qty' => 1]],
        ])->assertOk();
        $this->assertSame('shipped', $booked['order']->fresh()->status, 'rollup only runs on a Delhivery scan');

        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'DL', 'Delivered', [
            $this->scan('Delivered', 'DL', '2026-12-02 11:00:00', 'Kolkata'),
        ], location: 'Kolkata', at: '2026-12-02 11:00:00'));
        $this->refresh($booked['shipment']['id'])->assertOk();
        $this->assertSame('shipped', $booked['order']->fresh()->status, 'a new challan without a delivered shipment must not complete the order');
        Mail::assertNotSent(OrderMail::class, fn (OrderMail $m) => $m->event === OrderMail::DELIVERED);

        $challan = Challan::query()->where('order_id', $booked['order']->id)->whereNull('invoice_id')->value('id');
        $invoiceId = (int) $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => [$challan]])->assertCreated()->json('invoice.id');
        $waybill = '7664599988877';
        $this->reply('/api/cmu/create.json', [
            'success' => true, 'rmk' => '', 'packages' => [['status' => 'Success', 'waybill' => $waybill, 'refnum' => 'X', 'remarks' => ['']]],
        ]);
        $second = $this->api()->postJson("/api/v1/admin/invoices/{$invoiceId}/shipments", [
            'mode' => 'surface', 'weight_grams' => 1500, 'length_cm' => 30, 'breadth_cm' => 20, 'height_cm' => 15,
        ])->assertCreated()->json('data');
        $this->reply('/api/v1/packages/json/', $this->packet($waybill, 'DL', 'Delivered', [
            $this->scan('Delivered', 'DL', '2026-12-04 11:00:00', 'Kolkata'),
        ], location: 'Kolkata', at: '2026-12-04 11:00:00'));
        $this->refresh($second['id'])->assertOk();
        $this->assertSame('delivered', $booked['order']->fresh()->status);
        Mail::assertSent(OrderMail::class, fn (OrderMail $m) => $m->event === OrderMail::DELIVERED);
    }

    public function test_dl_status_type_with_rto_status_is_rto_and_does_not_deliver_the_order(): void
    {
        $booked = $this->booked();
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'DL', 'RTO', [
            $this->scan('RTO', 'DL', '2026-12-03 09:00:00'),
        ], location: 'Kolkata', at: '2026-12-03 09:00:00'));

        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'rto');
        $this->assertSame('shipped', $booked['order']->fresh()->status);
        Mail::assertNotSent(OrderMail::class, fn (OrderMail $m) => $m->event === OrderMail::DELIVERED);
    }

    public function test_ofd_emails_once_per_order_and_includes_the_awb(): void
    {
        $booked = $this->booked();
        $body = $this->packet($booked['waybill'], 'UD', 'Out for Delivery', [
            $this->scan('Out for Delivery', 'UD', '2026-12-01 09:00:00'),
        ], at: '2026-12-01 09:00:00');
        $this->reply('/api/v1/packages/json/', $body, $body);

        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'out_for_delivery');
        $this->refresh($booked['shipment']['id'])->assertOk();

        $ofd = Mail::sent(OrderMail::class)->filter(fn (OrderMail $m) => $m->event === OrderMail::OUT_FOR_DELIVERY);
        $this->assertCount(1, $ofd);
        $mail = $ofd->first();
        $this->assertSame($booked['waybill'], $mail->context);
        $this->assertStringContainsString($booked['waybill'], $mail->render());
        $this->assertSame('shipped', $booked['order']->fresh()->status);
    }

    public function test_forward_only_order_transitions_never_regress_or_touch_cancelled(): void
    {
        $booked = $this->booked();
        $booked['order']->update(['status' => 'cancelled']);
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
        ]));
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'picked_up');
        $this->assertSame('cancelled', $booked['order']->fresh()->status);

        $other = $this->booked();
        $this->reply('/api/v1/packages/json/', $this->packet($other['waybill'], 'DL', 'Delivered', [
            $this->scan('Delivered', 'DL', '2026-12-02 11:00:00'),
        ], at: '2026-12-02 11:00:00'));
        $this->refresh($other['shipment']['id'])->assertOk();
        $this->assertSame('delivered', $other['order']->fresh()->status);
        $timeline = $other['order']->fresh()->timeline;

        $this->reply('/api/v1/packages/json/', $this->packet($other['waybill'], 'UD', 'In Transit', [
            $this->scan('In Transit', 'UD', '2026-12-02 12:00:00'),
        ]));
        $this->refresh($other['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'delivered');
        $this->assertSame('delivered', $other['order']->fresh()->status);
        $this->assertSame($timeline, $other['order']->fresh()->timeline);
    }

    public function test_one_awb_ships_every_order_on_a_shared_invoice(): void
    {
        $orders = [];
        $challans = [];
        foreach (range(1, 2) as $n) {
            $order = Order::query()->create([
                'user_id' => $this->shopper->id, 'number' => 'OPL-'.Str::upper(Str::random(8)), 'status' => 'processing',
                'shipping_name' => 'Asha Roy', 'shipping_phone' => '+91 98765 43210', 'shipping_line1' => '1 Park St',
                'shipping_city' => 'Kolkata', 'shipping_state' => 'West Bengal', 'shipping_pincode' => '700016',
                'item_count' => 1, 'subtotal' => 1180, 'shipping_fee' => 0, 'grand_total' => 1180,
                'currency' => 'INR', 'payment_method' => 'zoho', 'payment_status' => 'paid',
            ]);
            $item = OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => 1, 'part_no' => 'MZ1', 'title' => 'Air Blower', 'unit_price' => 1180,
                'gst_rate' => 18, 'hsn' => '8467', 'qty' => 1, 'line_total' => 1180,
            ]);
            $this->api()->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
                'expected_version' => $order->fresh()->allocation_version,
                'lines' => [['order_item_id' => $item->id, 'branches' => ['KOLKATA' => 1]]],
            ])->assertOk();
            $sub = SubOrder::query()->where('order_id', $order->id)->firstOrFail();
            $this->api()->postJson("/api/v1/admin/sub-orders/{$sub->id}/challans", [
                'expected_version' => $sub->version,
                'lines' => $sub->items->map(fn ($i) => ['sub_order_item_id' => $i->id, 'qty' => 1])->all(),
            ])->assertOk();
            $orders[] = $order;
            $challans[] = Challan::query()->where('order_id', $order->id)->value('id');
        }

        $invoiceId = (int) $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => $challans])->assertCreated()->json('invoice.id');
        $waybill = '7664511122233';
        $this->reply('/api/cmu/create.json', [
            'success' => true, 'rmk' => '', 'packages' => [['status' => 'Success', 'waybill' => $waybill, 'refnum' => 'X', 'remarks' => ['']]],
        ]);
        $shipment = $this->api()->postJson("/api/v1/admin/invoices/{$invoiceId}/shipments", [
            'mode' => 'surface', 'weight_grams' => 1500, 'length_cm' => 30, 'breadth_cm' => 20, 'height_cm' => 15,
        ])->assertCreated()->json('data');

        $this->reply('/api/v1/packages/json/', $this->packet($waybill, 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
        ]));
        $this->refresh($shipment['id'])->assertOk();
        $this->assertSame('shipped', $orders[0]->fresh()->status);
        $this->assertSame('shipped', $orders[1]->fresh()->status);
    }

    public function test_split_warehouse_order_stays_shipped_until_every_awb_is_delivered(): void
    {
        $order = Order::query()->create([
            'user_id' => $this->shopper->id, 'number' => 'OPL-'.Str::upper(Str::random(8)), 'status' => 'processing',
            'shipping_name' => 'Asha Roy', 'shipping_phone' => '+91 98765 43210', 'shipping_line1' => '1 Park St',
            'shipping_city' => 'Kolkata', 'shipping_state' => 'West Bengal', 'shipping_pincode' => '700016',
            'item_count' => 2, 'subtotal' => 2360, 'shipping_fee' => 0, 'grand_total' => 2360,
            'currency' => 'INR', 'payment_method' => 'zoho', 'payment_status' => 'paid',
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => 1, 'part_no' => 'MZ1', 'title' => 'Air Blower', 'unit_price' => 1180,
            'gst_rate' => 18, 'hsn' => '8467', 'qty' => 2, 'line_total' => 2360,
        ]);
        $this->api()->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
            'expected_version' => $order->fresh()->allocation_version,
            'lines' => [['order_item_id' => $item->id, 'branches' => ['KOLKATA' => 1, 'DELHI' => 1]]],
        ])->assertOk();

        $subs = SubOrder::query()->where('order_id', $order->id)->orderBy('branch')->get();
        $this->assertCount(2, $subs);
        $shipments = [];
        foreach ($subs as $sub) {
            $this->api()->postJson("/api/v1/admin/sub-orders/{$sub->id}/challans", [
                'expected_version' => $sub->fresh()->version,
                'lines' => $sub->items->map(fn ($i) => ['sub_order_item_id' => $i->id, 'qty' => 1])->all(),
            ])->assertOk();
            $challan = Challan::query()->where('sub_order_id', $sub->id)->value('id');
            $invoiceId = (int) $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => [$challan]])->assertCreated()->json('invoice.id');
            $waybill = '76645'.substr(str_shuffle('0123456789'), 0, 8);
            $this->reply('/api/cmu/create.json', [
                'success' => true, 'rmk' => '', 'packages' => [['status' => 'Success', 'waybill' => $waybill, 'refnum' => 'X', 'remarks' => ['']]],
            ]);
            $row = $this->api()->postJson("/api/v1/admin/invoices/{$invoiceId}/shipments", [
                'mode' => 'surface', 'weight_grams' => 1500,
            ])->assertCreated()->json('data');
            $shipments[] = ['id' => $row['id'], 'waybill' => $waybill];
        }

        $this->reply('/api/v1/packages/json/', $this->packet($shipments[0]['waybill'], 'DL', 'Delivered', [
            $this->scan('Delivered', 'DL', '2026-12-02 11:00:00'),
        ], at: '2026-12-02 11:00:00'));
        $this->refresh($shipments[0]['id'])->assertOk();
        $this->assertSame('shipped', $order->fresh()->status);

        $this->reply('/api/v1/packages/json/', $this->packet($shipments[1]['waybill'], 'DL', 'Delivered', [
            $this->scan('Delivered', 'DL', '2026-12-03 11:00:00'),
        ], at: '2026-12-03 11:00:00'));
        $this->refresh($shipments[1]['id'])->assertOk();
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_public_track_hides_events_and_owner_payload_includes_them(): void
    {
        $booked = $this->booked();
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00', 'Tauru Hub'),
        ]));
        $this->refresh($booked['shipment']['id'])->assertOk();

        $this->app['auth']->forgetGuards();
        $public = $this->getJson('/api/v1/orders/track/'.$booked['order']->number)->assertOk();
        $public->assertJsonPath('data.shipments.0.waybill', $booked['waybill']);
        $public->assertJsonPath('data.shipments.0.tracking_status', 'picked_up');
        $public->assertJsonPath('data.status', 'picked_up');
        $public->assertJsonPath('data.shipments.0.expected_delivery_date', '2026-12-05');
        $public->assertJsonPath('data.shipments.0.location', 'Delhi');
        $public->assertJsonPath('data.shipments.0.tracking_url', 'https://www.delhivery.com/track/package/'.$booked['waybill']);
        $this->assertArrayNotHasKey('events', $public->json('data.shipments.0'));

        $owner = $this->shopperApi()->getJson('/api/v1/orders/'.$booked['order']->number)->assertOk();
        $owner->assertJsonPath('data.shipments.0.events.0.scan', 'Picked Up');
        $owner->assertJsonPath('data.shipments.0.events.0.location', 'Tauru Hub');

        $admin = $this->api()->getJson('/api/v1/admin/orders/'.$booked['order']->number)->assertOk();
        $admin->assertJsonPath('order.shipments.0.events.0.scan', 'Picked Up');
    }

    public function test_cancel_is_refused_after_pickup_and_events_are_idempotent(): void
    {
        $booked = $this->booked();
        $body = $this->packet($booked['waybill'], 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
        ]);
        $this->reply('/api/v1/packages/json/', $body, $body);
        $this->refresh($booked['shipment']['id'])->assertOk();
        $this->refresh($booked['shipment']['id'])->assertOk();
        $this->assertSame(1, ShipmentEvent::query()->where('shipment_id', $booked['shipment']['id'])->count());

        $this->api()->postJson('/api/v1/admin/shipments/'.$booked['shipment']['id'].'/cancel')
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'picked up'));
        $this->assertSame(Shipment::CREATED, Shipment::query()->find($booked['shipment']['id'])->status);
    }

    public function test_poll_batches_fifty_waybills_skips_terminal_and_stale_and_handles_per_awb_errors(): void
    {
        $booked = $this->booked();
        $invoice = $booked['invoice'];
        $waybills = [$booked['waybill']];
        for ($i = 0; $i < 49; $i++) {
            $awb = sprintf('76649%09d', $i);
            $waybills[] = $awb;
            Shipment::query()->create([
                'invoice_id' => $invoice,
                'active_invoice_id' => null,
                'branch' => 'KOLKATA',
                'status' => Shipment::CREATED,
                'tracking_status' => Shipment::TRACK_BOOKED,
                'reference' => 'REF-'.$i.'-'.Str::random(6),
                'waybill' => $awb,
                'pickup_location' => 'OPEL Kolkata WH',
                'payment_mode' => 'Prepaid',
                'cod_amount' => 0,
                'total_amount' => 1180,
                'mode' => 'surface',
                'weight_grams' => 1500,
            ]);
        }

        $delivered = $this->booked();
        Shipment::query()->whereKey($delivered['shipment']['id'])->update(['tracking_status' => Shipment::TRACK_DELIVERED]);

        $stale = $this->booked();
        Shipment::query()->whereKey($stale['shipment']['id'])->update([
            'created_at' => now()->subDays(31),
            'last_scan_at' => null,
        ]);

        $staleScan = $this->booked();
        Shipment::query()->whereKey($staleScan['shipment']['id'])->update([
            'tracking_status' => Shipment::TRACK_IN_TRANSIT,
            'last_scan_at' => now()->subDays(31),
        ]);

        $cancelledAtDelhivery = $this->booked();
        Shipment::query()->whereKey($cancelledAtDelhivery['shipment']['id'])->update([
            'tracking_status' => Shipment::TRACK_CANCELLED,
        ]);

        $this->reply('/api/v1/packages/json/', function () use ($waybills) {
            $rows = [];
            foreach ($waybills as $i => $awb) {
                if ($i === 1) {
                    $rows[] = ['Shipment' => 'bad'];

                    continue;
                }
                $rows[] = [
                    'Shipment' => [
                        'AWB' => $awb,
                        'Status' => [
                            'Status' => 'Picked Up',
                            'StatusType' => 'PU',
                            'StatusDateTime' => '2026-11-30 15:10:00',
                            'StatusLocation' => 'Delhi',
                            'Instructions' => '',
                        ],
                        'Scans' => [],
                        'ExpectedDeliveryDate' => '2026-12-05',
                    ],
                ];
            }

            return ['ShipmentData' => $rows];
        });

        $this->sent = [];
        $this->artisan('shipping:poll-tracking')->assertSuccessful();

        $this->assertCount(1, $this->sent, 'terminal and stale shipments must not be polled');
        $query = parse_url($this->sent[0]->url(), PHP_URL_QUERY);
        parse_str((string) $query, $params);
        $requested = explode(',', $params['waybill'] ?? '');
        $this->assertCount(50, $requested);
        $this->assertContains($booked['waybill'], $requested);
        $this->assertNotContains($delivered['waybill'], $requested);
        $this->assertNotContains($stale['waybill'], $requested);
        $this->assertNotContains($staleScan['waybill'], $requested);
        $this->assertNotContains($cancelledAtDelhivery['waybill'], $requested);

        $this->assertTrue((bool) Shipment::query()->find($stale['shipment']['id'])->tracking_stale);
        $this->assertTrue((bool) Shipment::query()->find($staleScan['shipment']['id'])->tracking_stale);
        $this->assertSame('picked_up', Shipment::query()->find($booked['shipment']['id'])->tracking_status);
        $this->assertSame('booked', Shipment::query()->where('waybill', $waybills[1])->value('tracking_status'));
        $this->assertNotNull(Shipment::query()->where('waybill', $waybills[1])->value('tracking_error'));
    }

    public function test_unauthorised_tracking_is_logged_at_error_without_the_token(): void
    {
        // Keep the allocation-time B2B purchase-bag push out of the error-log count.
        Queue::fake([PushPurchaseBagToB2b::class]);
        Log::spy();
        $booked = $this->booked();
        $this->reply('/api/v1/packages/json/', [401, ['Error' => 'Unauthorized']]);

        $this->refresh($booked['shipment']['id'])->assertStatus(502);

        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'Delhivery tracking unauthorised')
            && ! str_contains($message.json_encode($context), 'test-token'));
    }

    public function test_pending_after_in_transit_does_not_regress_or_reenable_cancel(): void
    {
        $booked = $this->booked();
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
        ]), $this->packet($booked['waybill'], 'UD', 'Pending', [
            $this->scan('Pending', 'UD', '2026-12-01 09:00:00'),
        ]));
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'picked_up');
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'picked_up');
        $this->api()->postJson('/api/v1/admin/shipments/'.$booked['shipment']['id'].'/cancel')
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'picked up'));
        $this->assertSame(Shipment::CREATED, Shipment::query()->find($booked['shipment']['id'])->status);
    }

    public function test_manual_mark_shipped_is_labelled_marked_by_admin(): void
    {
        $booked = $this->booked();
        $this->api()->patchJson('/api/v1/admin/orders/'.$booked['order']->number.'/fulfilment', ['status' => 'shipped'])
            ->assertOk()
            ->assertJsonPath('order.status', 'shipped');
        $shipped = collect($booked['order']->fresh()->timeline)->firstWhere('key', 'shipped');
        $this->assertSame('marked by admin', $shipped['note']);
    }

    public function test_customer_tracking_flow_advances_packed_picked_up_in_transit_completed_while_admin_stays_standard(): void
    {
        $booked = $this->booked();
        $number = $booked['order']->number;

        // 1. Invoiced & booked (not picked up yet): admin is still processing, customer sees packed + 5-step timeline.
        $this->api()->getJson('/api/v1/admin/orders/'.$number)->assertOk()->assertJsonPath('order.status', 'processing');
        $ownerPacked = $this->shopperApi()->getJson('/api/v1/orders/'.$number)->assertOk();
        $ownerPacked->assertJsonPath('data.status', 'packed');
        $ownerPacked->assertJsonPath('data.timeline.0.key', 'placed');
        $ownerPacked->assertJsonPath('data.timeline.0.done', true);
        $ownerPacked->assertJsonPath('data.timeline.1.key', 'packed');
        $ownerPacked->assertJsonPath('data.timeline.1.done', true);
        $ownerPacked->assertJsonPath('data.timeline.2.key', 'picked_up');
        $ownerPacked->assertJsonPath('data.timeline.2.current', true);

        // 2. Picked up (PU): admin moves to shipped, customer sees picked_up.
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'PU', 'Picked Up', [
            $this->scan('Picked Up', 'PU', '2026-11-30 15:10:00'),
        ]));
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'picked_up');
        $this->api()->getJson('/api/v1/admin/orders/'.$number)->assertOk()->assertJsonPath('order.status', 'shipped');
        $ownerPicked = $this->shopperApi()->getJson('/api/v1/orders/'.$number)->assertOk();
        $ownerPicked->assertJsonPath('data.status', 'picked_up');
        $ownerPicked->assertJsonPath('data.timeline.2.done', true);
        $ownerPicked->assertJsonPath('data.timeline.3.current', true);

        // 3. In transit (UD): customer sees in_transit.
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'UD', 'In Transit', [
            $this->scan('In Transit', 'UD', '2026-12-01 09:00:00'),
        ], at: '2026-12-01 09:00:00'));
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'in_transit');
        $ownerTransit = $this->shopperApi()->getJson('/api/v1/orders/'.$number)->assertOk();
        $ownerTransit->assertJsonPath('data.status', 'in_transit');
        $ownerTransit->assertJsonPath('data.timeline.3.done', true);
        $ownerTransit->assertJsonPath('data.timeline.4.current', true);

        // 4. Delivered (DL): admin sees delivered, customer sees completed (all 5 steps done).
        $this->reply('/api/v1/packages/json/', $this->packet($booked['waybill'], 'DL', 'Delivered', [
            $this->scan('Delivered', 'DL', '2026-12-02 11:00:00'),
        ], at: '2026-12-02 11:00:00'));
        $this->refresh($booked['shipment']['id'])->assertOk()->assertJsonPath('data.tracking_status', 'delivered');
        $this->api()->getJson('/api/v1/admin/orders/'.$number)->assertOk()->assertJsonPath('order.status', 'delivered');
        $ownerDone = $this->shopperApi()->getJson('/api/v1/orders/'.$number)->assertOk();
        $ownerDone->assertJsonPath('data.status', 'completed');
        $ownerDone->assertJsonPath('data.timeline.4.key', 'completed');
        $ownerDone->assertJsonPath('data.timeline.4.done', true);
    }
}
