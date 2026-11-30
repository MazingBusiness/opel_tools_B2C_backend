<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Auth\Models\User;
use App\Modules\Fulfilment\Models\Challan;
use App\Modules\Fulfilment\Models\ChallanItem;
use App\Modules\Fulfilment\Models\InvoiceItem;
use App\Modules\Fulfilment\Models\SubOrder;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Services\DelhiveryClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Delhivery responses below follow Delhivery's documented shapes; none of these calls is live. */
class ShipmentTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private User $shopper;

    /** @var array<string, list<mixed>> path => queued responses (array body, [status, body], or Throwable) */
    private array $replies = [];

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'services.delhivery.token' => 'test-token',
            'services.delhivery.base_url' => 'https://dlv.test',
            'branches.KOLKATA.pincode_placeholder' => false,
            'branches.KOLKATA.delhivery_pickup' => 'OPEL Kolkata WH',
        ]);
        $this->app->instance(DelhiveryClient::class, new DelhiveryClient);
        $this->token = Admin::factory()->super()->create()->createToken('admin', ['admin'])->plainTextToken;
        $this->shopper = User::factory()->create();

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
            if ($reply instanceof \Throwable) {
                throw $reply;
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

    private function invoice(string $payment = 'zoho', float $price = 1180): int
    {
        $order = Order::query()->create([
            'user_id' => $this->shopper->id, 'number' => 'OPL-'.Str::upper(Str::random(8)), 'status' => 'processing',
            'shipping_name' => 'Asha Roy', 'shipping_phone' => '+91 98765 43210', 'shipping_line1' => '1 Park St',
            'shipping_city' => 'Kolkata', 'shipping_state' => 'West Bengal', 'shipping_pincode' => '700016',
            'item_count' => 1, 'subtotal' => $price, 'shipping_fee' => 0, 'grand_total' => $price,
            'currency' => 'INR', 'payment_method' => $payment, 'payment_status' => $payment === 'cod' ? 'pending' : 'paid',
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => 1, 'part_no' => 'MZ1', 'title' => 'Air Blower', 'unit_price' => $price,
            'gst_rate' => 18, 'hsn' => '8467', 'qty' => 1, 'line_total' => $price,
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
        $challan = Challan::query()->where('order_id', $order->id)->value('id');

        return (int) $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => [$challan]])->assertCreated()->json('invoice.id');
    }

    private function created(string $waybill = '1490811234567', string $ref = 'X'): array
    {
        return ['success' => true, 'rmk' => '', 'packages' => [['status' => 'Success', 'waybill' => $waybill, 'refnum' => $ref, 'remarks' => ['']]]];
    }

    private function book(int $invoiceId)
    {
        return $this->api()->postJson("/api/v1/admin/invoices/{$invoiceId}/shipments", [
            'mode' => 'surface', 'weight_grams' => 1500, 'length_cm' => 30, 'breadth_cm' => 20, 'height_cm' => 15,
        ]);
    }

    public function test_prepaid_shipment_is_booked_with_invoice_details_and_waybill_saved(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', $this->created());

        $this->book($id)->assertCreated()
            ->assertJsonPath('data.status', 'created')
            ->assertJsonPath('data.waybill', '1490811234567')
            ->assertJsonPath('data.payment_mode', 'Prepaid')
            ->assertJsonPath('data.cod_amount', 0);

        $this->assertCount(1, $this->sent);
        parse_str($this->sent[0]->body(), $form);
        $this->assertSame('json', $form['format']);
        $data = json_decode($form['data'], true);
        $this->assertSame(['name' => 'OPEL Kolkata WH'], $data['pickup_location']);
        $s = $data['shipments'][0];
        $number = Shipment::query()->value('reference');
        $this->assertSame($number, $s['order']);
        $this->assertSame($number, $s['seller_inv']);
        $this->assertSame('9876543210', $s['phone']);
        $this->assertSame('700016', $s['pin']);
        $this->assertSame('Prepaid', $s['payment_mode']);
        $this->assertSame('1500', $s['weight']);
        $this->assertSame(30, $s['shipment_length']);
        $this->assertSame('Surface', $s['shipping_mode']);
        $this->assertSame('', $s['waybill']);
        $this->assertSame('Token test-token', $this->sent[0]->header('Authorization')[0]);
    }

    public function test_cod_invoice_collects_the_invoice_total(): void
    {
        $id = $this->invoice('cod', 2360);
        $this->reply('/api/cmu/create.json', $this->created());

        $this->book($id)->assertCreated()->assertJsonPath('data.payment_mode', 'COD')->assertJsonPath('data.cod_amount', 2360);
        parse_str($this->sent[0]->body(), $form);
        $this->assertSame('2360.00', json_decode($form['data'], true)['shipments'][0]['cod_amount']);
    }

    public function test_second_booking_is_refused_while_one_is_active(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', $this->created());
        $this->book($id)->assertCreated();

        $this->book($id)->assertStatus(409);
        $this->assertCount(1, $this->sent);
        $this->assertDatabaseCount('shipments', 1);
    }

    public function test_rejection_frees_the_invoice_and_retry_uses_a_new_reference(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json',
            ['success' => false, 'rmk' => '', 'packages' => [['status' => 'Fail', 'waybill' => '', 'remarks' => ['Pincode not serviceable']]]],
            $this->created('1490800000002'),
        );

        $first = $this->book($id)->assertCreated()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'Pincode not serviceable')->json('data');
        $second = $this->book($id)->assertCreated()->assertJsonPath('data.status', 'created')->json('data');

        $this->assertSame($first['reference'].'-2', $second['reference']);
        $this->assertNull(Shipment::query()->find($first['id'])->active_invoice_id);
    }

    public function test_unauthorised_reply_is_a_failure_not_a_maybe(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', [401, ['detail' => 'Invalid token']]);

        $this->book($id)->assertCreated()->assertJsonPath('data.status', 'failed');
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function unclearReplies(): iterable
    {
        yield 'timeout' => [new ConnectionException('timed out')];
        yield 'server error' => [[502, 'Bad Gateway']];
        yield 'duplicate reference' => [['success' => false, 'rmk' => '', 'packages' => [['status' => 'Fail', 'waybill' => '', 'remarks' => ['Duplicate order id']]]]];
    }

    #[DataProvider('unclearReplies')]
    public function test_unclear_reply_needs_check_and_keeps_the_invoice_locked(mixed $reply): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', $reply);

        $this->book($id)->assertCreated()->assertJsonPath('data.status', 'needs_check');
        $this->book($id)->assertStatus(409);
    }

    public function test_check_finds_the_shipment_by_reference(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', new ConnectionException('timed out'));
        $shipment = $this->book($id)->json('data');
        $this->reply('/api/v1/packages/json/', ['ShipmentData' => [['Shipment' => ['AWB' => '1490899999999', 'Status' => ['Status' => 'Manifested']]]]]);

        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/check")->assertOk()
            ->assertJsonPath('data.status', 'created')->assertJsonPath('data.waybill', '1490899999999');
        $this->assertSame(['ref_ids' => $shipment['reference']], $this->queryOf(end($this->sent)));
    }

    public function test_check_with_no_match_marks_failed_and_frees_the_invoice(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', new ConnectionException('timed out'));
        $shipment = $this->book($id)->json('data');
        $notFound = ['Error' => 'No such waybill or Order Id found']; // live shape, Nov 2026

        // Too fresh to trust a miss: stays locked.
        $this->reply('/api/v1/packages/json/', $notFound);
        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/check")->assertOk()->assertJsonPath('data.status', 'needs_check');
        $this->book($id)->assertStatus(409);

        $this->travel(11)->minutes();
        $this->reply('/api/v1/packages/json/', $notFound);
        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/check")->assertOk()->assertJsonPath('data.status', 'failed');
        $this->reply('/api/cmu/create.json', $this->created());
        $this->book($id)->assertCreated()->assertJsonPath('data.status', 'created');
    }

    public function test_live_suspicious_consignee_rejection_is_a_failure_with_delhivery_remark(): void
    {
        $id = $this->invoice();
        // Live reply (Nov 2026, err ER0005) for a consignee named "TEST DO NOT SHIP".
        $this->reply('/api/cmu/create.json', [
            'success' => false, 'package_count' => 1, 'upload_wbn' => 'UPL1', 'cod_amount' => 0.0,
            'rmk' => 'An internal Error has occurred, Please get in touch with client.support@delhivery.com',
            'packages' => [['waybill' => '', 'refnum' => 'X', 'status' => 'Fail', 'serviceable' => true, 'sort_code' => 'DEL/MPP',
                'err_code' => 'ER0005', 'remarks' => ['Crashing while saving package due to exception suspicious order/consignee. Package might have been partially saved.']]],
        ]);

        $this->book($id)->assertCreated()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', fn ($e) => str_starts_with($e, 'Crashing while saving package due to exception suspicious order/consignee.'));
    }

    public function test_check_with_an_unrecognised_lookup_error_changes_nothing(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', new ConnectionException('timed out'));
        $shipment = $this->book($id)->json('data');
        $this->travel(11)->minutes();
        $this->reply('/api/v1/packages/json/', ['Error' => 'Login or API Key Required']);

        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/check")->assertStatus(502);
        $this->assertSame('needs_check', Shipment::query()->find($shipment['id'])->status);
    }

    public function test_check_when_delhivery_is_down_changes_nothing(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', new ConnectionException('timed out'));
        $shipment = $this->book($id)->json('data');
        $this->reply('/api/v1/packages/json/', [503, 'down']);

        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/check")->assertStatus(502);
        $this->assertSame('needs_check', Shipment::query()->find($shipment['id'])->status);
    }

    public function test_late_create_reply_does_not_overwrite_a_settled_row(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', function () {
            // Another admin settled it while this call was in flight.
            Shipment::query()->update(['status' => Shipment::FAILED, 'active_invoice_id' => null]);

            return $this->created();
        });

        $this->book($id)->assertCreated()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.waybill', null);
    }

    public function test_check_refuses_a_booked_shipment(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', $this->created());
        $shipment = $this->book($id)->json('data');

        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/check")->assertStatus(422);
    }

    public function test_cancel_frees_the_invoice_and_a_failed_cancel_keeps_it_booked(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', $this->created());
        $shipment = $this->book($id)->json('data');

        $this->reply('/api/p/edit', ['status' => false, 'remark' => 'Shipment already picked up']);
        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/cancel")->assertStatus(502);
        $this->assertSame('created', Shipment::query()->find($shipment['id'])->status);

        $this->reply('/api/p/edit', ['status' => true, 'remark' => 'Shipment has been cancelled', 'waybill' => '1490811234567']);
        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled_by', fn ($v) => $v !== null);
        $this->assertSame(['waybill' => '1490811234567', 'cancellation' => 'true'], json_decode(end($this->sent)->body(), true));

        $this->api()->postJson("/api/v1/admin/shipments/{$shipment['id']}/cancel")->assertStatus(422);
        $this->reply('/api/cmu/create.json', $this->created('1490800000003'));
        $this->book($id)->assertCreated()->assertJsonPath('data.status', 'created');
    }

    public function test_label_returns_the_delhivery_pdf_link_only_for_booked_shipments(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', new ConnectionException('timed out'));
        $pending = $this->book($id)->json('data');
        $this->api()->getJson("/api/v1/admin/shipments/{$pending['id']}/label")->assertStatus(422);

        $this->reply('/api/v1/packages/json/', ['ShipmentData' => [['Shipment' => ['AWB' => '1490811234567', 'Status' => ['Status' => 'Manifested']]]]]);
        $this->api()->postJson("/api/v1/admin/shipments/{$pending['id']}/check")->assertOk();
        $this->reply('/api/p/packing_slip', ['packages_found' => 1, 'packages' => [['pdf_download_link' => 'https://s3.example/label.pdf']]]);

        $this->api()->getJson("/api/v1/admin/shipments/{$pending['id']}/label")->assertOk()->assertJsonPath('data.url', 'https://s3.example/label.pdf');
        $this->assertSame(['wbns' => '1490811234567', 'pdf' => 'true'], $this->queryOf(end($this->sent)));
    }

    public function test_warehouse_without_real_pincode_or_pickup_name_cannot_ship(): void
    {
        $id = $this->invoice();
        config(['branches.KOLKATA.delhivery_pickup' => '']);
        $this->api()->getJson("/api/v1/admin/invoices/{$id}/shipments")->assertOk()->assertJsonPath('ready', false);
        $this->book($id)->assertStatus(422);

        config(['branches.KOLKATA.delhivery_pickup' => 'OPEL Kolkata WH', 'branches.KOLKATA.pincode_placeholder' => true]);
        $this->book($id)->assertStatus(422);

        $this->assertSame([], $this->sent);
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_mixed_payment_types_are_blocked_at_invoice_and_at_shipment(): void
    {
        // Invoice level: same customer and address, one COD and one prepaid order.
        $this->invoiceChallansOnly('cod');
        $this->invoiceChallansOnly('zoho');
        $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => Challan::query()->pluck('id')->all()])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'COD and prepaid'));

        // Shipment level: an invoice that already mixes them (made before the invoice guard existed).
        $id = $this->api()->postJson('/api/v1/admin/invoices', ['challan_ids' => [Challan::query()->value('id')]])->assertCreated()->json('invoice.id');
        $line = InvoiceItem::query()->where('invoice_id', $id)->firstOrFail();
        $prepaidChallanItem = ChallanItem::query()->whereKeyNot($line->challan_item_id)->firstOrFail();
        $line->replicate()->fill([
            'order_id' => Order::query()->where('payment_method', 'zoho')->value('id'),
            'challan_item_id' => $prepaidChallanItem->id,
        ])->save();

        $this->book($id)->assertStatus(422);
        $this->assertSame([], $this->sent);
    }

    public function test_branch_limited_admin_cannot_touch_other_branch_shipments(): void
    {
        $id = $this->invoice();
        $this->reply('/api/cmu/create.json', $this->created());
        $shipment = $this->book($id)->json('data');
        $limited = Admin::factory()->limited(['fulfilment'], ['MUMBAI'])->create()->createToken(Admin::TOKEN_NAME, ['admin'])->plainTextToken;
        $as = function () use ($limited) {
            $this->app['auth']->forgetGuards();

            return $this->withToken($limited);
        };

        $as()->getJson("/api/v1/admin/invoices/{$id}/shipments")->assertNotFound();
        $as()->postJson("/api/v1/admin/invoices/{$id}/shipments", ['mode' => 'surface', 'weight_grams' => 500])->assertNotFound();
        $as()->postJson("/api/v1/admin/shipments/{$shipment['id']}/cancel")->assertNotFound();
        $as()->getJson("/api/v1/admin/shipments/{$shipment['id']}/label")->assertNotFound();
        $as()->postJson('/api/v1/admin/pickup-requests', ['branch' => 'KOLKATA', 'pickup_date' => now()->toDateString(), 'pickup_time' => '14:00', 'package_count' => 1])->assertNotFound();
        $this->assertCount(1, $this->sent);
    }

    public function test_pickup_request_is_saved_only_when_delhivery_confirms(): void
    {
        $date = now()->addDay()->toDateString();
        $body = ['branch' => 'KOLKATA', 'pickup_date' => $date, 'pickup_time' => '14:00', 'package_count' => 3];

        $this->reply('/fm/request/new/', [400, ['error' => ['message' => 'Pickup already requested for this slot']]]);
        $this->api()->postJson('/api/v1/admin/pickup-requests', $body)->assertStatus(502);
        $this->assertDatabaseCount('pickup_requests', 0);

        $this->reply('/fm/request/new/', ['pickup_id' => 98765, 'pickup_date' => $date, 'expected_package_count' => 3]);
        $this->api()->postJson('/api/v1/admin/pickup-requests', $body)->assertCreated()->assertJsonPath('data.delhivery_pickup_id', '98765');
        $this->assertSame([
            'pickup_location' => 'OPEL Kolkata WH', 'pickup_date' => $date, 'pickup_time' => '14:00:00', 'expected_package_count' => 3,
        ], json_decode(end($this->sent)->body(), true));

        $this->api()->getJson('/api/v1/admin/pickup-requests')->assertOk()->assertJsonCount(1, 'data');
        $this->api()->postJson('/api/v1/admin/pickup-requests', $body)->assertStatus(409);
        $this->api()->postJson('/api/v1/admin/pickup-requests', [...$body, 'branch' => 'DELHI'])->assertStatus(422);
        $this->api()->postJson('/api/v1/admin/pickup-requests', [...$body, 'pickup_date' => now()->subDay()->toDateString()])->assertStatus(422);
    }

    public function test_booking_validates_the_box(): void
    {
        $id = $this->invoice();
        $this->api()->postJson("/api/v1/admin/invoices/{$id}/shipments", ['mode' => 'air', 'weight_grams' => 0, 'length_cm' => 10])
            ->assertStatus(422)->assertJsonValidationErrors(['mode', 'weight_grams', 'breadth_cm', 'height_cm']);
    }

    /** @return array<string, string> */
    private function queryOf(Request $r): array
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return $q;
    }

    private function invoiceChallansOnly(string $payment): void
    {
        $order = Order::query()->create([
            'user_id' => $this->shopper->id, 'number' => 'OPL-'.Str::upper(Str::random(8)), 'status' => 'processing',
            'shipping_name' => 'Asha Roy', 'shipping_phone' => '919876543210', 'shipping_line1' => '1 Park St',
            'shipping_city' => 'Kolkata', 'shipping_state' => 'West Bengal', 'shipping_pincode' => '700016',
            'item_count' => 1, 'subtotal' => 100, 'shipping_fee' => 0, 'grand_total' => 100,
            'currency' => 'INR', 'payment_method' => $payment, 'payment_status' => 'paid',
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => 1, 'part_no' => 'MZ'.$payment, 'title' => 'Part', 'unit_price' => 100,
            'gst_rate' => 18, 'hsn' => '8467', 'qty' => 1, 'line_total' => 100,
        ]);
        $this->api()->postJson("/api/v1/admin/orders/{$order->number}/allocate", [
            'expected_version' => $order->fresh()->allocation_version,
            'lines' => [['order_item_id' => $item->id, 'branches' => ['KOLKATA' => 1]]],
        ])->assertOk();
        $sub = SubOrder::query()->where('order_id', $order->id)->firstOrFail();
        $this->api()->postJson("/api/v1/admin/sub-orders/{$sub->id}/challans", [
            'expected_version' => $sub->version, 'lines' => $sub->items->map(fn ($i) => ['sub_order_item_id' => $i->id, 'qty' => 1])->all(),
        ])->assertOk();
    }
}
