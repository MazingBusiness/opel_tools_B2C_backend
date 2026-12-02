<?php

namespace Tests\Feature;

use App\Modules\Address\Models\Address;
use App\Modules\Admin\Models\Admin;
use App\Modules\Auth\Models\User;
use App\Modules\Catalog\Services\B2bCatalogSync;
use App\Modules\Fulfilment\Models\Challan;
use App\Modules\Fulfilment\Models\Invoice;
use App\Modules\Fulfilment\Models\SubOrder;
use App\Modules\Fulfilment\Support\AddressKey;
use App\Modules\Fulfilment\Support\TaxSnapshot;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Order\Support\OrderTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZohoInvoicePushTest extends TestCase
{
    use RefreshDatabase;

    private function actAsAdmin(): Admin
    {
        $admin = Admin::factory()->super()->create();
        $token = $admin->createToken(Admin::TOKEN_NAME, ['admin'])->plainTextToken;
        $this->withToken($token);

        return $admin;
    }

    private function enableZoho(): void
    {
        Cache::forget('zoho_books.access_token');
        config([
            'zoho_books.organization_id' => '600000001',
            'zoho_books.client_id' => 'cid',
            'zoho_books.client_secret' => 'secret',
            'zoho_books.refresh_token' => 'refresh',
            'zoho_books.party_code_field' => 'cf_party_code',
            'zoho_books.account_id' => 'ACC-777',
            'zoho_books.accounts_base' => 'https://accounts.zoho.in',
            'zoho_books.api_base' => 'https://www.zohoapis.in/books/v3',
            'branches.KOLKATA.zoho_location_id' => 'LOC-KOL-1',
            'branches.DELHI.zoho_location_id' => 'LOC-DEL-2',
            'branches.MUMBAI.zoho_location_id' => 'LOC-MUM-3',
        ]);
    }

    /** @return array{invoice: Invoice, address: Address} */
    private function makeInvoice(
        string $branch = 'KOLKATA',
        string $shippingState = 'West Bengal',
        float $gstRate = 18.0,
        ?string $zohoContactId = 'ZC-100',
        ?string $zohoItemId = 'ZI-999',
        float $unitPrice = 1180.00,
    ): array {
        $user = User::factory()->create();
        $address = Address::query()->create([
            'user_id' => $user->id,
            'name' => 'Alok Kumar',
            'phone' => '9876543210',
            'line1' => '12 Park Street',
            'city' => $shippingState === 'West Bengal' ? 'Kolkata' : 'Mumbai',
            'state' => $shippingState,
            'pincode' => $shippingState === 'West Bengal' ? '700016' : '400001',
            'type' => 'home',
        ]);
        if ($zohoContactId !== null) {
            $address->forceFill(['zoho_contact_id' => $zohoContactId])->save();
        }

        $order = Order::query()->create([
            'user_id' => $user->id,
            'address_id' => $address->id,
            'number' => 'OPL-Z-'.random_int(1000, 9999),
            'status' => 'processing',
            'shipping_name' => $address->name,
            'shipping_phone' => $address->phone,
            'shipping_line1' => $address->line1,
            'shipping_city' => $address->city,
            'shipping_state' => $address->state,
            'shipping_pincode' => $address->pincode,
            'item_count' => 1,
            'subtotal' => $unitPrice,
            'shipping_fee' => 0,
            'grand_total' => $unitPrice,
            'currency' => 'INR',
            'payment_method' => 'cod',
            'payment_status' => 'unpaid',
            'timeline' => OrderTimeline::forStatus('processing', now()),
        ]);

        $orderItem = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => 1,
            'variant_id' => 1,
            'part_no' => 'MZ100',
            'title' => 'Impact Drill',
            'unit_price' => $unitPrice,
            'gst_rate' => $gstRate,
            'hsn' => '84672100',
            'qty' => 1,
            'line_total' => $unitPrice,
        ]);

        $sub = SubOrder::query()->create([
            'order_id' => $order->id,
            'number' => 'SO/KOL/'.random_int(1000, 9999).'/26-27',
            'branch' => $branch,
            'status' => 'challaned',
            'version' => 1,
        ]);
        $subItem = $sub->items()->create([
            'order_item_id' => $orderItem->id,
            'part_no' => 'MZ100',
            'qty' => 1,
            'qty_challaned' => 1,
        ]);

        $intra = ($branch === 'KOLKATA' && $shippingState === 'West Bengal');
        $gross = (int) round($unitPrice * 100);
        $taxable = (int) round($gross * 100 / (100 + $gstRate));
        $tax = $gross - $taxable;
        $cgst = $intra ? intdiv($tax, 2) : 0;
        $sgst = $intra ? $tax - $cgst : 0;
        $igst = $intra ? 0 : $tax;

        $invoice = Invoice::query()->create([
            'number' => 'KOL/C/'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT).'/26-27',
            'branch' => $branch,
            'user_id' => $user->id,
            'address_key' => AddressKey::of($order),
            'billing_name' => $address->name,
            'billing_phone' => $address->phone,
            'billing_line1' => $address->line1,
            'billing_city' => $address->city,
            'billing_state' => $address->state,
            'billing_pincode' => $address->pincode,
            'intra_state' => $intra,
            'taxable_total' => $taxable / 100,
            'cgst_total' => $cgst / 100,
            'sgst_total' => $sgst / 100,
            'igst_total' => $igst / 100,
            'round_off' => 0,
            'grand_total' => $unitPrice,
        ]);

        $challan = Challan::query()->create([
            'number' => 'CH/KOL/'.random_int(1000, 9999).'/26-27',
            'order_id' => $order->id,
            'sub_order_id' => $sub->id,
            'branch' => $branch,
            'address_key' => AddressKey::of($order),
            'invoice_id' => $invoice->id,
        ]);
        $challanItem = $challan->items()->create([
            'sub_order_item_id' => $subItem->id,
            'order_item_id' => $orderItem->id,
            'part_no' => 'MZ100',
            'title' => 'Impact Drill',
            'unit_price' => $unitPrice,
            'gst_rate' => $gstRate,
            'hsn' => '84672100',
            'qty' => 1,
        ]);

        $invoice->items()->create([
            'challan_item_id' => $challanItem->id,
            'order_id' => $order->id,
            'title' => 'Impact Drill',
            'part_no' => 'MZ100',
            'hsn' => '84672100',
            'zoho_item_id' => $zohoItemId,
            'qty' => 1,
            'unit_price' => $unitPrice,
            'gst_rate' => $gstRate,
            'taxable' => $taxable / 100,
            'cgst' => $cgst / 100,
            'sgst' => $sgst / 100,
            'igst' => $igst / 100,
            'line_total' => $unitPrice,
        ]);

        return ['invoice' => $invoice->fresh('items'), 'address' => $address];
    }

    public function test_intra_state_push_sends_gst_tax_id_item_id_and_ignore_auto_number(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice(branch: 'KOLKATA', shippingState: 'West Bengal', gstRate: 18.0, zohoItemId: 'ZI-555');

        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/invoices*' => Http::response([
                'code' => 0,
                'invoice' => ['invoice_id' => 'ZINV-1001', 'total' => 1180.00],
            ]),
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_SENT)
            ->assertJsonPath('invoice.zoho_invoice_id', 'ZINV-1001');

        Http::assertSent(function (Request $req) use ($invoice): bool {
            if (! str_contains($req->url(), '/books/v3/invoices')) {
                return false;
            }
            $body = $req->data();

            return str_contains($req->url(), 'ignore_auto_number_generation=true')
                && $body['customer_id'] === 'ZC-100'
                && $body['branch_id'] === 'LOC-KOL-1'
                && $body['invoice_number'] === $invoice->number
                && $body['is_inclusive_tax'] === true
                && $body['shipping_charge'] === 0
                && $body['line_items'][0]['item_id'] === 'ZI-555'
                && $body['line_items'][0]['tax_id'] === '2435622000000031213'
                && $body['line_items'][0]['account_id'] === 'ACC-777';
        });
    }

    public function test_inter_state_push_syncs_missing_contact_and_omits_null_item_id(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice, 'address' => $address] = $this->makeInvoice(
            branch: 'KOLKATA',
            shippingState: 'Maharashtra',
            gstRate: 18.0,
            zohoContactId: null,
            zohoItemId: null,
        );

        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-2', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/contacts*' => Http::response([
                'code' => 0,
                'contact' => ['contact_id' => 'ZC-NEW-9'],
            ]),
            'www.zohoapis.in/books/v3/invoices*' => Http::response([
                'code' => 0,
                'invoice' => ['invoice_id' => 'ZINV-2002', 'total' => 1180.00],
            ]),
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_SENT)
            ->assertJsonPath('invoice.zoho_invoice_id', 'ZINV-2002');

        $this->assertSame('ZC-NEW-9', $address->fresh()->zoho_contact_id);

        Http::assertSent(function (Request $req): bool {
            if (! str_contains($req->url(), '/books/v3/invoices')) {
                return false;
            }
            $line = $req->data()['line_items'][0];

            return $req->data()['customer_id'] === 'ZC-NEW-9'
                && $line['tax_id'] === '2435622000000031111'
                && ! array_key_exists('item_id', $line);
        });
    }

    public function test_inactive_12_percent_slab_requires_admin_pick_and_recalculates_invoice_totals(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice(branch: 'KOLKATA', shippingState: 'West Bengal', gstRate: 12.0, unitPrice: 1180.00);
        $item = $invoice->items->first();

        $this->getJson("/api/v1/admin/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_meta.missing_tax_item_ids.0', $item->id);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertStatus(422);

        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-3', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/invoices*' => Http::response([
                'code' => 0,
                'invoice' => ['invoice_id' => 'ZINV-3003', 'total' => 1180.00],
            ]),
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho", [
            'line_taxes' => [$item->id => 18],
        ])
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_SENT);

        $fresh = $invoice->fresh('items');
        $this->assertSame('1180.00', (string) $fresh->grand_total);
        $this->assertSame('1000.00', (string) $fresh->taxable_total);
        $this->assertSame('90.00', (string) $fresh->cgst_total);
        $this->assertSame('90.00', (string) $fresh->sgst_total);
        $this->assertSame('18.00', (string) $fresh->items->first()->gst_rate);
    }

    public function test_timeout_sets_needs_check_and_retry_deduplicates_via_lookup(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice();

        $postAttempts = 0;
        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-4', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/invoices*' => function (Request $req) use ($invoice, &$postAttempts) {
                if ($req->method() === 'POST') {
                    $postAttempts++;
                    throw new ConnectionException('cURL timed out');
                }

                return Http::response([
                    'code' => 0,
                    'invoices' => [
                        ['invoice_id' => 'ZINV-EXISTING', 'invoice_number' => $invoice->number, 'total' => 1180.00],
                    ],
                ]);
            },
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_NEEDS_CHECK);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_SENT)
            ->assertJsonPath('invoice.zoho_invoice_id', 'ZINV-EXISTING');

        $this->assertSame(1, $postAttempts);
    }

    public function test_total_mismatch_flags_invoice_and_blocks_repush(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice(unitPrice: 1180.00);

        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-5', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/invoices*' => Http::response([
                'code' => 0,
                'invoice' => ['invoice_id' => 'ZINV-DIFF', 'total' => 1180.50],
            ]),
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_MISMATCH)
            ->assertJsonPath('invoice.zoho_invoice_id', 'ZINV-DIFF');

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertStatus(409);
    }

    public function test_in_flight_pushing_status_blocks_concurrent_push(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice();
        $invoice->update(['zoho_status' => Invoice::ZOHO_PUSHING]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertStatus(409);
    }

    public function test_tax_snapshot_prefers_products_tax_over_product_taxes_and_sync_stores_zoho_item_id(): void
    {
        $sync = app(B2bCatalogSync::class);
        $now = now();
        $taxId = $sync->upsertTax($now);

        $sync->upsertItem([
            'part_no' => 'MZ-ZOHO-1',
            'name' => 'Zoho Synced Drill',
            'mrp' => 500,
            'tax' => 28,
            'zoho_item_id' => '2435622000009999999',
            'stocks' => [['warehouse_id' => 1, 'warehouse_name' => 'Kolkata', 'qty' => 5]],
            'category_group' => ['id' => 1, 'name' => 'POWER TOOLS'],
            'category' => ['id' => 1, 'name' => 'DRILLS', 'image' => null],
        ], $now, $taxId);

        $product = DB::table('products')->where('name', 'Zoho Synced Drill')->first();
        $this->assertSame('2435622000009999999', $product->zoho_item_id);

        $snap = TaxSnapshot::forProduct((int) $product->id);
        $this->assertSame(28.0, $snap['gst_rate']);

        // Missing products.tax stays null even if legacy product_taxes has 18%
        DB::table('products')->where('id', $product->id)->update(['tax' => null]);
        $this->assertNull(TaxSnapshot::forProduct((int) $product->id)['gst_rate']);
    }

    public function test_null_gst_rate_requires_admin_pick_and_does_not_default_to_zero(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice(gstRate: 18.0, unitPrice: 1180.00);
        $item = $invoice->items->first();
        $item->update(['gst_rate' => null, 'taxable' => 1180.00, 'cgst' => 0, 'sgst' => 0, 'igst' => 0]);

        $this->getJson("/api/v1/admin/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_meta.missing_tax_item_ids', [$item->id]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertStatus(422);
    }

    public function test_stale_pushing_status_recovers_via_lookup_without_duplicate_create(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice();
        Invoice::query()->where('id', $invoice->id)->update([
            'zoho_status' => Invoice::ZOHO_PUSHING,
            'updated_at' => now()->subMinutes(5),
        ]);

        $postAttempts = 0;
        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-stale', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/invoices*' => function (Request $req) use ($invoice, &$postAttempts) {
                if ($req->method() === 'POST') {
                    $postAttempts++;
                }

                return Http::response([
                    'code' => 0,
                    'invoices' => [
                        ['invoice_id' => 'ZINV-STALE-1', 'invoice_number' => $invoice->number, 'total' => 1180.00],
                    ],
                ]);
            },
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_SENT)
            ->assertJsonPath('invoice.zoho_invoice_id', 'ZINV-STALE-1');

        $this->assertSame(0, $postAttempts);
    }

    public function test_needs_check_does_not_downgrade_to_failed_when_contact_sync_errors(): void
    {
        $this->actAsAdmin();
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice(zohoContactId: null);
        $invoice->update(['zoho_status' => Invoice::ZOHO_NEEDS_CHECK]);

        Http::fake([
            'accounts.zoho.in/oauth/v2/token' => Http::response(['access_token' => 'tok-nc', 'expires_in' => 3600]),
            'www.zohoapis.in/books/v3/contacts*' => Http::response(['code' => 500, 'message' => 'Zoho down'], 500),
        ]);

        $this->postJson("/api/v1/admin/invoices/{$invoice->id}/push-zoho")
            ->assertOk()
            ->assertJsonPath('invoice.zoho_status', Invoice::ZOHO_NEEDS_CHECK);
    }

    public function test_build_payload_attaches_account_id_to_every_line_item_and_omits_when_unset(): void
    {
        $this->enableZoho();
        ['invoice' => $invoice] = $this->makeInvoice(branch: 'KOLKATA', shippingState: 'West Bengal', gstRate: 18.0);
        $first = $invoice->items->first();
        $firstChallanItem = \App\Modules\Fulfilment\Models\ChallanItem::query()->findOrFail($first->challan_item_id);
        $secondChallanItem = \App\Modules\Fulfilment\Models\ChallanItem::query()->create([
            'challan_id' => $firstChallanItem->challan_id,
            'sub_order_item_id' => $firstChallanItem->sub_order_item_id,
            'order_item_id' => $firstChallanItem->order_item_id,
            'part_no' => 'MZ2',
            'title' => 'Second item',
            'hsn' => '8467',
            'gst_rate' => 18.0,
            'unit_price' => 590.00,
            'qty' => 1,
        ]);
        $invoice->items()->create([
            'challan_item_id' => $secondChallanItem->id,
            'order_id' => $first->order_id,
            'title' => 'Second item',
            'part_no' => 'MZ2',
            'hsn' => '8467',
            'zoho_item_id' => 'ZI-556',
            'qty' => 1,
            'unit_price' => 590.00,
            'gst_rate' => 18.0,
            'taxable' => 500.00,
            'cgst' => 45.00,
            'sgst' => 45.00,
            'igst' => 0.00,
            'line_total' => 590.00,
        ]);
        $invoice->load('items');

        $svc = app(\App\Modules\Fulfilment\Services\ZohoInvoiceService::class);
        $payload = $svc->buildPayload($invoice, 'ZC-100', 'LOC-KOL-1');
        $this->assertCount(2, $payload['line_items']);
        $this->assertSame('ACC-777', $payload['line_items'][0]['account_id']);
        $this->assertSame('ACC-777', $payload['line_items'][1]['account_id']);

        config(['zoho_books.account_id' => null]);
        $payloadWithout = $svc->buildPayload($invoice, 'ZC-100', 'LOC-KOL-1');
        $this->assertArrayNotHasKey('account_id', $payloadWithout['line_items'][0]);
        $this->assertArrayNotHasKey('account_id', $payloadWithout['line_items'][1]);
    }
}
