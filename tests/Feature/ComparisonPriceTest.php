<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Models\Overrides\ProductVariantOverride;
use App\Modules\Catalog\Models\Product;
use App\Modules\Wishlist\Models\WishlistItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComparisonPriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_and_pdp_expose_comparison_price_and_leave_unit_price_unchanged(): void
    {
        $product = Product::factory()->create();
        $product->defaultVariant->update([
            'unit_price' => 100,
            'list_price' => 100,
            'mrp' => 100,
            'current_stock' => 5,
        ]);

        $list = $this->getJson('/api/v1/products')->assertOk();
        $list->assertJsonPath('data.0.unit_price', '110.00')
            ->assertJsonPath('data.0.mrp', '110.00')
            ->assertJsonPath('data.0.comparison_price', '144.74');

        $pdp = $this->getJson('/api/v1/products/'.$product->id)->assertOk();
        $pdp->assertJsonPath('data.variants.0.unit_price', '110.00')
            ->assertJsonPath('data.variants.0.mrp', '110.00')
            ->assertJsonPath('data.variants.0.comparison_price', '144.74');
    }

    public function test_cart_and_wishlist_expose_comparison_price_per_variant(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['published' => true, 'approved' => true]);
        $variant = $product->defaultVariant;
        $variant->update([
            'unit_price' => 100,
            'list_price' => 100,
            'mrp' => 100,
            'current_stock' => 5,
        ]);

        CartItem::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'qty' => 2,
        ]);
        WishlistItem::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.0.variant.unit_price', '110.00')
            ->assertJsonPath('data.0.variant.comparison_price', '144.74')
            ->assertJsonPath('meta.subtotal', 220)
            ->assertJsonPath('meta.savings', 69.48);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/wishlist')
            ->assertOk()
            ->assertJsonPath('data.0.product.unit_price', '110.00')
            ->assertJsonPath('data.0.product.comparison_price', '144.74');
    }

    public function test_comparison_price_uses_real_mrp_when_unit_price_is_overridden_below_it(): void
    {
        $product = Product::factory()->create();
        $variant = $product->defaultVariant;
        $variant->update([
            'unit_price' => 1000,
            'list_price' => 1000,
            'mrp' => 1000,
            'current_stock' => 5,
        ]);
        ProductVariantOverride::query()->create([
            'product_variant_id' => $variant->id,
            'unit_price' => '750.00',
        ]);

        $this->getJson('/api/v1/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.variants.0.unit_price', '750.00')
            ->assertJsonPath('data.variants.0.mrp', '1100.00')
            ->assertJsonPath('data.variants.0.comparison_price', '1100.00');
    }

    public function test_comparison_price_uses_divisor_when_override_is_not_below_mrp(): void
    {
        $product = Product::factory()->create();
        $variant = $product->defaultVariant;
        $variant->update([
            'unit_price' => 1000,
            'list_price' => 1000,
            'mrp' => 1000,
            'current_stock' => 5,
        ]);
        ProductVariantOverride::query()->create([
            'product_variant_id' => $variant->id,
            'unit_price' => '1100.00',
            'list_price' => '1100.00',
            'mrp' => '1100.00',
        ]);

        $this->getJson('/api/v1/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.variants.0.unit_price', '1100.00')
            ->assertJsonPath('data.variants.0.mrp', '1100.00')
            ->assertJsonPath('data.variants.0.comparison_price', '1447.37');
    }
}
