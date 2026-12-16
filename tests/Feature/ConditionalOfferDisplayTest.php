<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Services\PriceQuote;
use App\Modules\Order\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ConditionalOfferDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 06:00:00');
    }

    /** The label's % must equal displayPayload's discount_percent for the same final price and struck price. */
    private function assertLabelMatchesDisplay($res, Product $p): void
    {
        $v = $p->fresh()->defaultVariant;
        foreach ($res->json('data.variants.0.conditional_offers') as $o) {
            $quote = new PriceQuote((string) $v->baseUnitPrice(), $o['unit_price_when_met'], '0.00', Offer::query()->find($o['id']), []);
            $percent = $quote->displayPayload($v->comparisonPrice())['discount_percent'];
            $this->assertSame($percent.'% off', $o['discount_label']);
        }
    }

    /** B2B 100 -> base 110.00. */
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

    private function detail(?User $user, Product $p)
    {
        $req = $user ? $this->actingAs($user, 'sanctum') : $this->app['auth']->forgetGuards() ?? $this;

        return $this->getJson('/api/v1/products/'.$p->id)->assertOk();
    }

    public function test_min_quantity_offer_appears_with_clamped_unit_price(): void
    {
        $p = $this->product();
        // 30% of 110 = 77, clamped to the B2B price 100.
        $offer = $this->offer(['name' => 'Buy 3', 'discount_value' => 30, 'min_quantity' => 3], [$p->id]);

        $res = $this->getJson('/api/v1/products/'.$p->id)->assertOk();
        $res->assertJsonPath('data.variants.0.best_price', '110.00')
            ->assertJsonPath('data.variants.0.conditional_offers.0.id', $offer->id)
            ->assertJsonPath('data.variants.0.conditional_offers.0.name', 'Buy 3')
            ->assertJsonPath('data.variants.0.conditional_offers.0.min_quantity', 3)
            ->assertJsonPath('data.variants.0.conditional_offers.0.new_customers_only', false)
            ->assertJsonPath('data.variants.0.compare_at', '144.74')
            // Struck 144.74 -> 100.00: (14474 - 10000) * 100 / 14474 = 30.9%, shown as 30%.
            ->assertJsonPath('data.variants.0.conditional_offers.0.discount_label', '30% off')
            ->assertJsonPath('data.variants.0.conditional_offers.0.unit_price_when_met', '100.00')
            ->assertHeader('Vary', 'Authorization');
        $this->assertLabelMatchesDisplay($res, $p);
        $this->assertStringContainsString('max-age=60', (string) $res->headers->get('Cache-Control'));
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $offer->update(['allow_below_b2b' => true]);
        $this->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertJsonPath('data.variants.0.conditional_offers.0.unit_price_when_met', '77.00');
        $this->getJson('/api/v1/products/'.$p->id)->assertOk()
            // Struck 144.74 -> 77.00: (14474 - 7700) * 100 / 14474 = 46.8%, shown as 46%.
            ->assertJsonPath('data.variants.0.conditional_offers.0.discount_label', '46% off');
        $this->assertLabelMatchesDisplay($this->getJson('/api/v1/products/'.$p->id), $p);

        // Listing price is unchanged and carries no conditional offers.
        $this->getJson('/api/v1/products')->assertOk()->assertJsonMissingPath('data.0.conditional_offers');
    }

    public function test_new_customer_offer_only_for_logged_in_new_customers(): void
    {
        $p = $this->product();
        $offer = $this->offer(['name' => 'Welcome', 'discount_value' => 20, 'new_customers_only' => true], [$p->id]);

        // Guest.
        $this->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertJsonPath('data.variants.0.conditional_offers', []);

        // New logged-in customer.
        $new = User::factory()->create();
        $this->actingAs($new, 'sanctum')->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertJsonPath('data.variants.0.conditional_offers.0.id', $offer->id)
            ->assertJsonPath('data.variants.0.conditional_offers.0.new_customers_only', true)
            ->assertJsonPath('data.variants.0.conditional_offers.0.unit_price_when_met', '100.00');

        // Returning customer.
        $returning = User::factory()->create();
        Order::query()->create([
            'user_id' => $returning->id, 'number' => 'T'.uniqid(), 'status' => 'processing',
            'shipping_name' => 'A', 'shipping_phone' => '919876543210', 'shipping_line1' => '1 St',
            'shipping_city' => 'Pune', 'shipping_state' => 'MH', 'shipping_pincode' => '411001',
        ]);
        $this->actingAs($returning, 'sanctum')->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertJsonPath('data.variants.0.conditional_offers', []);
    }

    public function test_expired_scheduled_other_product_and_worse_offers_are_omitted(): void
    {
        $p = $this->product();
        $other = $this->product();
        $this->offer(['min_quantity' => 2, 'ends_at' => '2026-12-15 05:00:00'], [$p->id]);
        $this->offer(['min_quantity' => 2, 'starts_at' => '2026-12-16 05:00:00'], [$p->id]);
        $this->offer(['min_quantity' => 2, 'state' => 'paused'], [$p->id]);
        $this->offer(['min_quantity' => 2], [$other->id]);
        // Non-conditional offer: shown as the price, not in conditional_offers.
        $this->offer(['discount_value' => 5], [$p->id]);

        $res = $this->getJson('/api/v1/products/'.$p->id)->assertOk();
        $res->assertJsonPath('data.variants.0.best_price', '104.50')
            ->assertJsonPath('data.variants.0.conditional_offers', []);

        // Conditional 2% -> 107.80, worse than the shown 104.50: omitted.
        $this->offer(['discount_value' => 2, 'min_quantity' => 2], [$p->id]);
        // Conditional 20% -> 100 (B2B floor), better: listed.
        $better = $this->offer(['discount_value' => 20, 'min_quantity' => 2], [$p->id]);
        $this->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertJsonPath('data.variants.0.best_price', '104.50')
            ->assertJsonCount(1, 'data.variants.0.conditional_offers')
            ->assertJsonPath('data.variants.0.conditional_offers.0.id', $better->id);
    }

    public function test_label_follows_option_a_against_the_struck_price(): void
    {
        $p = $this->product();
        // allow_below_b2b: otherwise the B2B floor (100) would cap 88.00.
        $this->offer(['discount_value' => 20, 'min_quantity' => 2, 'allow_below_b2b' => true], [$p->id]);

        // Base 110.00, 20% -> 88.00. Struck 144.74: (14474 - 8800) * 100 / 14474 = 39.2%, shown as 39%.
        $this->getJson('/api/v1/products/'.$p->id)->assertOk()
            ->assertJsonPath('data.variants.0.compare_at', '144.74')
            ->assertJsonPath('data.variants.0.conditional_offers.0.unit_price_when_met', '88.00')
            ->assertJsonPath('data.variants.0.conditional_offers.0.discount_label', '39% off');
        $this->assertLabelMatchesDisplay($this->getJson('/api/v1/products/'.$p->id), $p);
    }
}
