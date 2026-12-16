<?php

namespace Tests\Feature;

use App\Modules\Address\Models\Address;
use App\Modules\Auth\Models\User;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Overrides\ProductVariantOverride;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Services\PriceQuote;
use App\Modules\Offer\Services\PriceService;
use App\Modules\Offer\Support\OfferStatus;
use App\Modules\Order\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OfferPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 06:00:00');
    }

    /** B2B price 100 -> base 110.00 after markup. */
    private function product(float $b2b = 100, array $attrs = []): Product
    {
        $product = Product::factory()->create(['published' => true, 'approved' => true, ...$attrs]);
        $product->defaultVariant->update(['unit_price' => $b2b, 'list_price' => $b2b, 'mrp' => $b2b, 'current_stock' => 20]);

        return $product->fresh();
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @param  list<array{0: string, 1: int, 2?: bool}>  $targets
     */
    private function offer(array $attrs, array $targets = []): Offer
    {
        $offer = Offer::query()->create([
            'name' => 'Offer',
            'type' => 'product_discount',
            'state' => 'active',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            // Existing scenarios predate the B2B floor; floor tests set this to false.
            'allow_below_b2b' => true,
            ...$attrs,
        ]);
        foreach ($targets as $t) {
            $offer->targets()->create(['target_type' => $t[0], 'target_id' => $t[1], 'excluded' => $t[2] ?? false]);
        }

        return $offer;
    }

    private function sqlPrice(ProductVariant $variant): string
    {
        $row = ProductVariant::query()->whereKey($variant->id)
            ->selectRaw(ProductVariant::effectivePriceSql().' as p')->first();

        return number_format((float) $row->p, 2, '.', '');
    }

    public function test_product_offer_sets_best_price_on_listing_pdp_and_cart(): void
    {
        $product = $this->product();
        $offer = $this->offer(['badge_text' => '10% off'], [['product', $product->id]]);

        $this->getJson('/api/v1/products')->assertOk()
            ->assertJsonPath('data.0.unit_price', '110.00')
            ->assertJsonPath('data.0.best_price', '99.00')
            ->assertJsonPath('data.0.offer_discount', '11.00')
            ->assertJsonPath('data.0.offers.0.id', $offer->id)
            ->assertJsonPath('data.0.offers.0.badge_text', '10% off')
            ->assertJsonPath('data.0.offers.0.applied', true);

        $this->getJson('/api/v1/products/'.$product->id)->assertOk()
            ->assertJsonPath('data.variants.0.best_price', '99.00');

        $user = User::factory()->create();
        CartItem::query()->create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $product->defaultVariant->id, 'qty' => 2]);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk()
            ->assertJsonPath('data.0.variant.best_price', '99.00')
            ->assertJsonPath('data.0.line_total', 198)
            ->assertJsonPath('meta.subtotal', 198);
    }

    public function test_category_brand_and_group_targets_with_exclusions(): void
    {
        $a = $this->product();
        $b = $this->product(100, ['category_id' => $a->category_id]);
        $c = $this->product();

        $this->offer(['type' => 'category_brand_sale'], [['category', $a->category_id], ['product', $b->id, true]]);
        $this->offer(['type' => 'category_brand_sale', 'discount_type' => 'flat', 'discount_value' => 5], [['brand', $c->brand_id]]);

        $this->assertSame('99.00', $a->defaultVariant->priceQuote($a)->final);
        $this->assertSame('110.00', $b->defaultVariant->priceQuote($b)->final);
        $this->assertSame('105.00', $c->defaultVariant->priceQuote($c)->final);

        $d = $this->product();
        $this->offer(['priority' => 5, 'discount_value' => 20], [['group', $d->group_id]]);
        $this->assertSame('88.00', $d->defaultVariant->priceQuote($d)->final);
    }

    public function test_category_offer_reaches_products_in_subcategories(): void
    {
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id, 'category_group_id' => $parent->category_group_id]);
        $grandchild = Category::factory()->create(['parent_id' => $child->id, 'category_group_id' => $parent->category_group_id]);
        $inChild = $this->product(100, ['category_id' => $child->id]);
        $inGrandchild = $this->product(100, ['category_id' => $grandchild->id]);
        $excluded = $this->product(100, ['category_id' => $grandchild->id]);
        $outside = $this->product();

        $this->offer(['type' => 'category_brand_sale'], [['category', $parent->id], ['product', $excluded->id, true]]);

        foreach ([$inChild, $inGrandchild] as $p) {
            $this->assertSame('99.00', $p->defaultVariant->priceQuote($p)->final);
            $this->assertSame('99.00', $this->sqlPrice($p->defaultVariant));
        }
        foreach ([$excluded, $outside] as $p) {
            $this->assertSame('110.00', $p->defaultVariant->priceQuote($p)->final);
            $this->assertSame('110.00', $this->sqlPrice($p->defaultVariant));
        }

        // Excluding a subcategory removes its whole branch.
        $this->offer(['priority' => 9, 'discount_value' => 50], [['category', $parent->id], ['category', $child->id, true]]);
        $this->assertSame('99.00', $inGrandchild->defaultVariant->priceQuote($inGrandchild)->final);
        $this->assertSame('99.00', $this->sqlPrice($inGrandchild->defaultVariant));
    }

    public function test_priority_then_lowest_price_then_oldest_wins(): void
    {
        $p = $this->product();
        $this->offer(['discount_value' => 30, 'priority' => 0], [['product', $p->id]]);
        $high = $this->offer(['discount_value' => 5, 'priority' => 10], [['product', $p->id]]);
        $this->assertSame($high->id, $p->defaultVariant->priceQuote($p)->applied?->id);
        $this->assertSame('104.50', $p->defaultVariant->priceQuote($p)->final);

        $better = $this->offer(['discount_type' => 'flat', 'discount_value' => 20, 'priority' => 10], [['product', $p->id]]);
        $this->assertSame($better->id, $p->defaultVariant->priceQuote($p)->applied?->id);

        $tie = $this->product();
        $older = $this->offer(['discount_type' => 'flat', 'discount_value' => 10], [['product', $tie->id]]);
        $this->offer(['discount_type' => 'flat', 'discount_value' => 10], [['product', $tie->id]]);
        $this->assertSame($older->id, $tie->defaultVariant->priceQuote($tie)->applied?->id);
    }

    public function test_cap_special_price_floor_and_rounding(): void
    {
        $p = $this->product(1000); // base 1100.00
        $this->offer(['discount_value' => 50, 'discount_cap' => 100], [['product', $p->id]]);
        $this->assertSame('1000.00', $p->defaultVariant->priceQuote($p)->final);

        $s = $this->product(1000);
        $this->offer(['discount_type' => 'special_price', 'discount_value' => 799], [['product', $s->id]]);
        $this->assertSame('799.00', $s->defaultVariant->priceQuote($s)->final);

        $f = $this->product();
        $this->offer(['discount_type' => 'flat', 'discount_value' => 500], [['product', $f->id]]);
        $this->assertSame('1.00', $f->defaultVariant->priceQuote($f)->final);

        // 115.00 x 7.30% = 8.395 -> 8.40 (half up).
        $r = $this->product();
        ProductVariantOverride::query()->create(['product_variant_id' => $r->defaultVariant->id, 'unit_price' => '115.00']);
        $r = $r->fresh();
        $this->offer(['discount_value' => 7.30], [['product', $r->id]]);
        $this->assertSame('106.60', $r->defaultVariant->priceQuote($r)->final);
        $this->assertSame('106.60', $this->sqlPrice($r->defaultVariant));

        // A special price above base does not apply.
        $n = $this->product();
        $this->offer(['discount_type' => 'special_price', 'discount_value' => 500], [['product', $n->id]]);
        $q = $n->defaultVariant->priceQuote($n);
        $this->assertSame('110.00', $q->final);
        $this->assertNull($q->applied);
        $this->assertSame([], $q->offers);
    }

    public function test_schedule_and_state_drive_status_and_pricing_by_server_time(): void
    {
        $p = $this->product();
        $offer = $this->offer([
            'starts_at' => '2026-12-15 08:00:00',
            'ends_at' => '2026-12-15 10:00:00',
        ], [['product', $p->id]]);

        $this->assertSame(OfferStatus::Scheduled, $offer->statusAt(now()));
        $this->assertSame('110.00', $p->defaultVariant->priceQuote($p)->final);

        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->assertSame(OfferStatus::Live, $offer->statusAt(now()));
        $this->assertSame('99.00', $p->defaultVariant->priceQuote($p)->final);
        $this->assertSame('99.00', $this->sqlPrice($p->defaultVariant));

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->assertSame(OfferStatus::Ended, $offer->statusAt(now()));
        $this->assertSame('110.00', $p->defaultVariant->priceQuote($p)->final);
        $this->assertSame('110.00', $this->sqlPrice($p->defaultVariant));

        Carbon::setTestNow('2026-12-15 09:00:00');
        $offer->update(['state' => 'paused']);
        $this->assertSame(OfferStatus::Paused, $offer->statusAt(now()));
        $this->assertSame('110.00', $p->defaultVariant->priceQuote($p)->final);

        $offer->update(['state' => 'draft']);
        $this->assertSame(OfferStatus::Draft, $offer->statusAt(now()));
        $this->assertSame('110.00', $p->defaultVariant->priceQuote($p)->final);
    }

    public function test_inactive_types_and_cart_conditions_do_not_change_product_prices(): void
    {
        $p = $this->product();
        $this->offer(['type' => 'coupon'], [['product', $p->id]]);
        $this->offer(['type' => 'deal_of_the_day'], [['product', $p->id]]);
        $this->offer(['type' => 'clearance'], [['product', $p->id]]);
        $this->offer(['min_quantity' => 3], [['product', $p->id]]);
        $this->offer(['new_customers_only' => true], [['product', $p->id]]);

        $this->assertSame('110.00', $p->defaultVariant->priceQuote($p)->final);
        $this->assertSame('110.00', $this->sqlPrice($p->defaultVariant));
    }

    public function test_sort_and_filter_use_offer_price(): void
    {
        $cheap = $this->product(100);  // 110
        $dear = $this->product(120);   // 132 -> 66 with 50% off
        $this->offer(['discount_value' => 50], [['product', $dear->id]]);

        $this->getJson('/api/v1/products?sort=price_low_to_high')->assertOk()
            ->assertJsonPath('data.0.id', $dear->id);

        $this->getJson('/api/v1/products?min=0&max=100')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $dear->id);
    }

    public function test_php_and_sql_prices_agree(): void
    {
        mt_srand(42);
        $this->fakerSeed();

        // Awkward B2B prices: markup half-paise boundaries, small prices, and the ones that failed before.
        $awkward = [2779.03, 1008.70, 99.99, 0.01, 0.05, 0.45, 0.91, 0.95, 1.15, 4.55, 254.45, 649.55, 1847.85, 4069.95];
        $products = collect($awkward)->map(fn (float $b2b) => $this->product($b2b))
            ->concat(collect(range(1, 12))->map(fn (int $i) => $this->product(mt_rand(50, 500000) / 100)))
            ->values();
        ProductVariantOverride::query()->create(['product_variant_id' => $products[0]->defaultVariant->id, 'unit_price' => '0.80']);
        ProductVariantOverride::query()->create(['product_variant_id' => $products[1]->defaultVariant->id, 'unit_price' => '333.33']);

        // Every offer type, clamped (B2B floor on) and unclamped, on every product.
        $n = $products->count();
        foreach (['percentage', 'flat', 'special_price'] as $type) {
            foreach ([false, true] as $allowBelowB2b) {
                foreach ($products as $k => $p) {
                    $b2b = (float) $p->defaultVariant->b2bValue('unit_price');
                    $value = match ($type) {
                        'percentage' => [10, 33.33, 57.61, 90][$k % 4],
                        'flat' => round($b2b * [0.05, 0.5, 1.5][$k % 3], 2) + 0.01,
                        'special_price' => max(0.5, round($b2b * [0.2, 0.7, 0.95][$k % 3], 2)),
                    };
                    $offer = $this->offer([
                        'discount_type' => $type,
                        'discount_value' => $value,
                        'discount_cap' => $type === 'percentage' && $k % 3 === 0 ? round($b2b * 0.1, 2) + 0.01 : null,
                        'allow_below_b2b' => $allowBelowB2b,
                        'priority' => $k % 3,
                        'applies_to' => 'all',
                    ], $k % 5 === 0 ? [['product', $products[($k + 1) % $n]->id, true]] : []);
                }
            }
        }

        // Random offers as before (product / category / brand / group targets).
        $types = ['percentage', 'flat', 'special_price'];
        foreach (range(1, 15) as $i) {
            $p = $products[mt_rand(0, $n - 1)];
            $target = [['product', $p->id], ['category', $p->category_id], ['brand', $p->brand_id], ['group', $p->group_id]][mt_rand(0, 3)];
            $type = $types[mt_rand(0, 2)];
            $this->offer([
                'type' => mt_rand(0, 1) ? 'product_discount' : 'category_brand_sale',
                'discount_type' => $type,
                'discount_value' => $type === 'percentage' ? mt_rand(1, 9000) / 100 : mt_rand(1, 300000) / 100,
                'discount_cap' => mt_rand(0, 2) ? null : mt_rand(100, 50000) / 100,
                'priority' => mt_rand(0, 3),
                'allow_below_b2b' => (bool) mt_rand(0, 1),
                'applies_to' => $i === 15 ? 'all' : 'targeted',
            ], $i === 15 ? [['product', $products[2]->id, true]] : [$target]);
        }

        $checked = 0;
        foreach ($products as $p) {
            $p = $p->fresh();
            $php = $p->defaultVariant->priceQuote($p)->final;
            $this->assertSame($php, $this->sqlPrice($p->defaultVariant), "Variant {$p->defaultVariant->id}");
            $checked++;
        }
        $this->assertSame($n, $checked);

        // Listing sort by the SQL price must follow the PHP prices.
        $listed = collect($this->getJson('/api/v1/products?sort=price_low_to_high&per_page=50')->assertOk()->json('data'));
        $phpById = $products->mapWithKeys(fn (Product $p) => [$p->id => (float) $p->fresh()->defaultVariant->priceQuote($p->fresh())->final]);
        $listedPrices = $listed->pluck('id')->map(fn ($id) => $phpById[$id] ?? null)->filter(fn ($v) => $v !== null)->values()->all();
        $sorted = $listedPrices;
        sort($sorted);
        $this->assertSame($sorted, $listedPrices);
    }

    private function fakerSeed(): void
    {
        fake()->seed(20261215);
    }

    public function test_order_line_snapshots_offer_and_checkout_rejects_changed_prices(): void
    {
        $user = User::factory()->create();
        $address = Address::query()->create([
            'user_id' => $user->id, 'name' => 'Home', 'phone' => '919876543210', 'line1' => '1 Street',
            'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001', 'type' => 'home', 'is_default' => true,
        ]);
        $product = $this->product();
        $offer = $this->offer(['name' => 'Winter', 'ends_at' => '2026-12-15 07:00:00'], [['product', $product->id]]);
        CartItem::query()->create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $product->defaultVariant->id, 'qty' => 2]);

        // Offer ended after the shopper saw 198.00.
        Carbon::setTestNow('2026-12-15 07:00:00');
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', [
            'address_id' => $address->id, 'payment_method' => 'cod', 'expected_subtotal' => 198,
        ])->assertStatus(409)
            ->assertJsonPath('reason', 'prices_changed')
            ->assertJsonPath('subtotal', 220);
        $this->assertSame(0, Order::query()->count());

        Carbon::setTestNow('2026-12-15 06:30:00');
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', [
            'address_id' => $address->id, 'payment_method' => 'cod', 'expected_subtotal' => 198,
        ])->assertCreated();

        $line = Order::query()->with('items')->firstOrFail()->items->first();
        $this->assertSame('99.00', (string) $line->unit_price);
        $this->assertSame('110.00', (string) $line->base_unit_price);
        $this->assertSame('11.00', (string) $line->offer_discount);
        $this->assertSame($offer->id, $line->offer_id);
        $this->assertSame('Winter', $line->offer_name);
    }

    public function test_cached_payload_ttl_stops_at_the_next_offer_boundary(): void
    {
        $service = app(PriceService::class);
        $this->assertSame(600, $service->secondsUntilNextBoundary(600));

        $this->offer(['starts_at' => '2026-12-15 06:02:00']);
        $this->assertSame(120, $service->secondsUntilNextBoundary(600));

        $this->offer(['starts_at' => '2026-12-15 05:00:00', 'ends_at' => '2026-12-15 06:00:30']);
        $this->assertSame(30, $service->secondsUntilNextBoundary(600));
    }

    public function test_display_fields_compare_at_savings_and_floored_percent(): void
    {
        // No offer: base 110.00, synthetic comparison 144.74.
        $plain = $this->product();
        // Offer: base 100.00 -> special price 66.40. Struck price 131.58 (100 / 0.76), so 65.18 off = 49.5%, shown as 49.
        $offered = $this->product(90.91); // base 100.00
        $this->offer(['discount_type' => 'special_price', 'discount_value' => 66.40], [['product', $offered->id]]);

        $rows = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['144.74', '34.74', 24], [$rows[$plain->id]['compare_at'], $rows[$plain->id]['savings'], $rows[$plain->id]['discount_percent']]);
        $this->assertSame(['100.00', '66.40', '65.18', 49], [$rows[$offered->id]['unit_price'], $rows[$offered->id]['best_price'], $rows[$offered->id]['savings'], $rows[$offered->id]['discount_percent']]);

        $pdp = $this->getJson('/api/v1/products/'.$offered->id)->assertOk();
        $this->assertSame('131.58', $pdp->json('data.variants.0.compare_at'));
        $this->assertSame(49, $pdp->json('data.variants.0.discount_percent'));
        $this->assertNotNull($pdp->json('data.server_now'));
    }

    public function test_no_struck_price_when_comparison_is_not_above_best_price(): void
    {
        // MRP at or below the selling price still gets the synthetic comparison, so the null case
        // only arises when the comparison is not above best_price (e.g. a zero price).
        $product = $this->product();
        $product->defaultVariant->update(['mrp' => 50]);
        $this->getJson('/api/v1/products/'.$product->id)->assertOk()
            ->assertJsonPath('data.variants.0.compare_at', '144.74');

        $quote = new PriceQuote('0.00', '0.00', '0.00', null, []);
        $this->assertSame(['compare_at' => null, 'savings' => null, 'discount_percent' => null], $quote->displayPayload('0.00'));
        $this->assertSame(['compare_at' => null, 'savings' => null, 'discount_percent' => null], $quote->displayPayload(null));
    }

    public function test_wishlist_returns_offer_fields(): void
    {
        $product = $this->product();
        $offer = $this->offer(['badge_text' => 'Sale'], [['product', $product->id]]);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/wishlist', ['product_id' => $product->id])->assertSuccessful();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/wishlist')->assertOk()
            ->assertJsonPath('data.0.product.best_price', '99.00')
            ->assertJsonPath('data.0.product.offer_discount', '11.00')
            ->assertJsonPath('data.0.product.offers.0.id', $offer->id)
            ->assertJsonPath('data.0.product.compare_at', '144.74');
    }

    public function test_order_without_expected_subtotal_is_rejected(): void
    {
        $user = User::factory()->create();
        $address = Address::query()->create([
            'user_id' => $user->id, 'name' => 'Home', 'phone' => '919876543210', 'line1' => '1 Street',
            'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001', 'type' => 'home', 'is_default' => true,
        ]);
        $product = $this->product();
        CartItem::query()->create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $product->defaultVariant->id, 'qty' => 1]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', ['address_id' => $address->id, 'payment_method' => 'cod'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('expected_subtotal');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_offer_savings_and_percent_are_measured_against_the_struck_price(): void
    {
        // Base 110.00, struck 144.74, 10% offer -> final 99.00: saves 45.74 against the struck price = 31.6%, shown as 31.
        $product = $this->product();
        $this->offer(['discount_value' => 10], [['product', $product->id]]);

        $this->getJson('/api/v1/products/'.$product->id)->assertOk()
            ->assertJsonPath('data.variants.0.unit_price', '110.00')
            ->assertJsonPath('data.variants.0.best_price', '99.00')
            ->assertJsonPath('data.variants.0.compare_at', '144.74')
            ->assertJsonPath('data.variants.0.savings', '45.74')
            ->assertJsonPath('data.variants.0.discount_percent', 31);
    }

    public function test_without_a_struck_price_an_offer_is_measured_against_the_base_price(): void
    {
        $offer = new Offer(['name' => 'Offer']);
        $quote = new PriceQuote('110.00', '99.00', '11.00', $offer, [$offer]);

        $this->assertSame(
            ['compare_at' => null, 'savings' => '11.00', 'discount_percent' => 10],
            $quote->displayPayload(null),
        );
        // No offer and no struck price: nothing to show.
        $plain = new PriceQuote('110.00', '110.00', '0.00', null, []);
        $this->assertSame(['compare_at' => null, 'savings' => null, 'discount_percent' => null], $plain->displayPayload('100.00'));
    }
}
