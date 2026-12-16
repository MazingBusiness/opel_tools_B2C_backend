<?php

namespace Tests\Feature;

use App\Modules\Address\Models\Address;
use App\Modules\Auth\Models\User;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Services\CartPricingService;
use App\Modules\Offer\Support\OfferMath;
use App\Modules\Order\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CartConditionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 06:00:00');
    }

    /** B2B price $b2b -> base $b2b x 1.10. */
    private function product(float $b2b = 100): Product
    {
        $product = Product::factory()->create(['published' => true, 'approved' => true]);
        $product->defaultVariant->update(['unit_price' => $b2b, 'list_price' => $b2b, 'mrp' => $b2b, 'current_stock' => 50]);

        return $product->fresh();
    }

    private function offer(array $attrs, array $targets = []): Offer
    {
        $offer = Offer::query()->create([
            'name' => 'Offer',
            'type' => 'product_discount',
            'state' => 'active',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'applies_to' => $targets === [] ? 'all' : 'targeted',
            ...$attrs,
        ]);
        foreach ($targets as $id) {
            $offer->targets()->create(['target_type' => 'product', 'target_id' => $id, 'excluded' => false]);
        }

        return $offer;
    }

    private function addToCart(User $user, Product $product, int $qty): CartItem
    {
        return CartItem::query()->create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $product->defaultVariant->id, 'qty' => $qty]);
    }

    private function priorOrder(User $user, string $status): void
    {
        Order::query()->create([
            'user_id' => $user->id, 'number' => 'T'.uniqid(), 'status' => $status,
            'shipping_name' => 'A', 'shipping_phone' => '919876543210', 'shipping_line1' => '1 St',
            'shipping_city' => 'Pune', 'shipping_state' => 'MH', 'shipping_pincode' => '411001',
        ]);
    }

    private function sqlPrice(ProductVariant $variant): string
    {
        $row = ProductVariant::query()->whereKey($variant->id)->selectRaw(ProductVariant::effectivePriceSql().' as p')->first();

        return number_format((float) $row->p, 2, '.', '');
    }

    public function test_b2b_floor_clamps_unless_allowed(): void
    {
        // Base 110.00, B2B 100.00. 30% off would be 77.00.
        $p = $this->product();
        $offer = $this->offer(['discount_value' => 30], [$p->id]);
        $this->assertSame('100.00', $p->defaultVariant->priceQuote($p)->final);
        $this->assertSame('100.00', $this->sqlPrice($p->defaultVariant));

        $user = User::factory()->create();
        $this->addToCart($user, $p, 2);
        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        $this->assertSame('100.00', $cart->json('data.0.variant.best_price'));
        $this->assertTrue($cart->json('data.0.pricing.floor_applied'));
        $this->assertEquals(200, $cart->json('meta.subtotal'));

        $offer->update(['allow_below_b2b' => true]);
        $p = $p->fresh();
        $this->assertSame('77.00', $p->defaultVariant->priceQuote($p)->final);
        $this->assertSame('77.00', $this->sqlPrice($p->defaultVariant));
        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        $this->assertSame('77.00', $cart->json('data.0.variant.best_price'));
        $this->assertFalse($cart->json('data.0.pricing.floor_applied'));
    }

    public function test_listing_price_equals_cart_price_for_a_clamped_offer_and_sql_agrees(): void
    {
        $clamped = $this->product();      // 110 -> clamped to 100
        $plain = $this->product(200);     // 220, no offer
        $this->offer(['discount_value' => 40], [$clamped->id]);

        $listing = collect($this->getJson('/api/v1/products?sort=price_low_to_high')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('100.00', $listing[$clamped->id]['best_price']);
        $this->assertSame('100.00', $this->sqlPrice($clamped->defaultVariant));
        $this->assertSame([$clamped->id, $plain->id], $listing->keys()->all());

        // Price filters use the SQL price: the clamped product is not below its real price of 100.
        $below = collect($this->getJson('/api/v1/products?min=0&max=99')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($clamped->id, $below);
        $at = collect($this->getJson('/api/v1/products?min=100&max=100')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($clamped->id, $at);

        $user = User::factory()->create();
        $this->addToCart($user, $clamped, 1);
        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        $this->assertSame($listing[$clamped->id]['best_price'], $cart->json('data.0.variant.best_price'));
    }

    public function test_conditional_offer_is_cart_only_and_falls_back_when_unmet(): void
    {
        $p = $this->product();
        $this->offer(['discount_value' => 5], [$p->id]);                                  // 104.50, non-conditional
        $conditional = $this->offer(['name' => 'Buy 3', 'discount_value' => 20, 'min_quantity' => 3], [$p->id]); // 100 (B2B floor)

        $this->assertSame('104.50', $p->defaultVariant->priceQuote($p)->final);
        $this->getJson('/api/v1/products/'.$p->id)->assertOk()->assertJsonPath('data.variants.0.best_price', '104.50');
        $this->assertSame('104.50', $this->sqlPrice($p->defaultVariant));

        $user = User::factory()->create();
        $this->addToCart($user, $p, 1);
        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        // Unmet: falls back to the next-best non-conditional offer.
        $this->assertSame('104.50', $cart->json('data.0.pricing.unit_price'));
        $this->assertSame('Add 2 more to get Buy 3', $cart->json('meta.offer_hints.0.message'));

        CartItem::query()->where('user_id', $user->id)->update(['qty' => 3]);
        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        $this->assertSame('100.00', $cart->json('data.0.pricing.unit_price'));
        $this->assertSame($conditional->id, $cart->json('data.0.pricing.offer.id'));
        $this->assertSame([], $cart->json('meta.offer_hints'));
    }

    public function test_min_quantity_counts_eligible_units_across_lines(): void
    {
        $a = $this->product();
        $b = $this->product();
        $other = $this->product();
        $this->offer(['discount_value' => 20, 'min_quantity' => 3], [$a->id, $b->id]);

        $user = User::factory()->create();
        $this->addToCart($user, $a, 1);
        $this->addToCart($user, $b, 1);
        $this->addToCart($user, $other, 5);
        $lines = collect($this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk()->json('data'))->keyBy('product_id');
        // 1 + 1 eligible units < 3; the unrelated line does not count.
        $this->assertSame('110.00', $lines[$a->id]['pricing']['unit_price']);

        CartItem::query()->where('user_id', $user->id)->where('product_id', $b->id)->update(['qty' => 2]);
        $lines = collect($this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk()->json('data'))->keyBy('product_id');
        $this->assertSame('100.00', $lines[$a->id]['pricing']['unit_price']);
        $this->assertSame('100.00', $lines[$b->id]['pricing']['unit_price']);
        $this->assertSame('110.00', $lines[$other->id]['pricing']['unit_price']);
    }

    public function test_new_customer_ignores_cancelled_and_failed_orders(): void
    {
        $p = $this->product();
        $this->offer(['discount_value' => 20, 'new_customers_only' => true], [$p->id]);

        foreach ([['cancelled'], ['failed'], ['cancelled', 'failed'], ['pending_payment']] as $statuses) {
            $user = User::factory()->create();
            foreach ($statuses as $s) {
                $this->priorOrder($user, $s);
            }
            $this->addToCart($user, $p, 1);
            $this->assertSame('100.00', $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->json('data.0.pricing.unit_price'), implode(',', $statuses));
        }

        foreach (['delivered', 'processing'] as $status) {
            $user = User::factory()->create();
            $this->priorOrder($user, $status);
            $this->addToCart($user, $p, 1);
            $this->assertSame('110.00', $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->json('data.0.pricing.unit_price'), $status);
        }
    }

    public function test_at_most_one_offer_applies_to_a_line(): void
    {
        $p = $this->product();
        $this->offer(['discount_value' => 5, 'allow_below_b2b' => true], [$p->id]);
        $best = $this->offer(['discount_value' => 20, 'allow_below_b2b' => true], [$p->id]);
        $this->offer(['discount_value' => 10, 'min_quantity' => 1, 'allow_below_b2b' => true], [$p->id]);

        $user = User::factory()->create();
        $this->addToCart($user, $p, 2);
        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        // Best single offer: 20% -> 88.00, not stacked with the others.
        $this->assertSame('88.00', $cart->json('data.0.pricing.unit_price'));
        $this->assertSame('22.00', $cart->json('data.0.pricing.offer_discount'));
        $this->assertSame($best->id, $cart->json('data.0.pricing.offer.id'));
        $this->assertCount(1, $cart->json('data.0.variant.offers'));
        $this->assertSame(1, collect($p->defaultVariant->priceQuote($p)->offersPayload())->where('applied', true)->count());
    }

    public function test_order_total_equals_cart_breakdown_total(): void
    {
        $a = $this->product();
        $b = $this->product();
        $this->offer(['discount_value' => 20, 'min_quantity' => 3], [$a->id]);
        $this->offer(['discount_value' => 30], [$b->id]);

        $user = User::factory()->create();
        $address = Address::query()->create([
            'user_id' => $user->id, 'name' => 'Home', 'phone' => '919876543210', 'line1' => '1 Street',
            'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001', 'type' => 'home', 'is_default' => true,
        ]);
        $this->addToCart($user, $a, 3);
        $this->addToCart($user, $b, 2);

        $cart = $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->assertOk();
        $subtotal = $cart->json('meta.subtotal');
        $lineSum = collect($cart->json('data'))->sum(fn (array $r): float => (float) $r['pricing']['line_total']);
        $this->assertEquals($subtotal, $lineSum);
        // a: 100 x 3 (conditional, met, B2B floor), b: 100 x 2 (30% clamped to B2B).
        $this->assertEquals(500, $subtotal);

        $order = $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', [
            'address_id' => $address->id, 'payment_method' => 'cod', 'expected_subtotal' => $subtotal,
        ])->assertCreated();
        $saved = Order::query()->latest('id')->firstOrFail();
        $this->assertEquals($subtotal, (float) $saved->subtotal);
        $this->assertEquals($subtotal, (float) $saved->items()->sum('line_total'));
        $this->assertSame(OfferMath::fromCents(10000), (string) $saved->items()->where('product_id', $a->id)->first()->unit_price);
    }

    public function test_pending_payment_only_is_new_but_cod_order_is_not(): void
    {
        $p = $this->product();
        $this->offer(['discount_value' => 20, 'new_customers_only' => true], [$p->id]);
        $service = app(CartPricingService::class);

        // Online order abandoned before payment stays pending_payment.
        $abandoned = User::factory()->create();
        $this->priorOrder($abandoned, 'pending_payment');
        $this->assertTrue($service->isNewCustomer($abandoned->id));
        $this->addToCart($abandoned, $p, 1);
        $this->assertSame('100.00', $this->actingAs($abandoned, 'sanctum')->getJson('/api/v1/cart')->json('data.0.pricing.unit_price'));

        // COD orders are created as processing.
        $cod = User::factory()->create();
        $this->priorOrder($cod, 'processing');
        Order::query()->where('user_id', $cod->id)->update(['payment_method' => 'cod']);
        $this->assertFalse($service->isNewCustomer($cod->id));
        $this->addToCart($cod, $p, 1);
        $this->assertSame('110.00', $this->actingAs($cod, 'sanctum')->getJson('/api/v1/cart')->json('data.0.pricing.unit_price'));
    }

    public function test_guest_does_not_get_new_customer_offer_until_login(): void
    {
        // The cart API requires login, so the guest case is priced through the service directly.
        $p = $this->product();
        $this->offer(['discount_value' => 20, 'new_customers_only' => true], [$p->id]);
        $user = User::factory()->create();
        $this->addToCart($user, $p, 1);
        $items = CartItem::query()->where('user_id', $user->id)->with(['product', 'variant'])->get();
        $service = app(CartPricingService::class);

        $guest = $service->price($items, null);
        $this->assertSame('110.00', $guest['lines'][$items[0]->id]['unit_price']);
        $this->assertNull($guest['lines'][$items[0]->id]['offer']);

        $loggedIn = $service->price($items, $user->id);
        $this->assertSame('100.00', $loggedIn['lines'][$items[0]->id]['unit_price']);
        $this->assertSame('100.00', $this->actingAs($user, 'sanctum')->getJson('/api/v1/cart')->json('data.0.pricing.unit_price'));
    }
}
