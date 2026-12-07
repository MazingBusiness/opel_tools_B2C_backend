<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\Overrides\ProductOverride;
use App\Modules\Catalog\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrowseOrderTest extends TestCase
{
    use RefreshDatabase;

    private Category $grinder;

    private Brand $opel;

    private Brand $bosch;

    protected function setUp(): void
    {
        parent::setUp();
        $group = CategoryGroup::factory()->create(['name' => 'POWER TOOLS', 'slug' => 'power-tools']);
        $this->grinder = Category::factory()->create(['name' => 'ANGLE GRINDER', 'slug' => 'angle-grinder', 'category_group_id' => $group->id]);
        $this->opel = Brand::factory()->create(['name' => 'OPEL', 'slug' => 'opel']);
        $this->bosch = Brand::factory()->create(['name' => 'Bosch', 'slug' => 'bosch']);
    }

    private function priced(string $partNo, Brand $brand, float $price, int $stock = 5, ?string $name = null): Product
    {
        $product = Product::factory()->create([
            'name' => $name ?? 'Item '.$partNo,
            'category_id' => $this->grinder->id,
            'group_id' => $this->grinder->category_group_id,
            'brand_id' => $brand->id,
        ]);
        $product->defaultVariant->update(['part_no' => $partNo, 'unit_price' => $price, 'mrp' => $price, 'list_price' => $price, 'current_stock' => $stock]);

        return $product;
    }

    /**
     * @return array<string, Product>
     */
    private function catalog(): array
    {
        return [
            'boschCheap' => $this->priced('B-100', $this->bosch, 100),
            'opelDear' => $this->priced('O-900', $this->opel, 900),
            'opelCheap' => $this->priced('O-300', $this->opel, 300),
            'opelZero' => $this->priced('O-0', $this->opel, 0),
            'boschDear' => $this->priced('B-500', $this->bosch, 500),
            'opelOut' => $this->priced('O-OUT', $this->opel, 50, 0),
        ];
    }

    /**
     * @param  array<string, Product>  $p
     * @return list<int>
     */
    private function recommended(array $p): array
    {
        return [
            $p['opelCheap']->id, $p['opelDear']->id,
            $p['boschCheap']->id, $p['boschDear']->id,
            $p['opelZero']->id,
            $p['opelOut']->id,
        ];
    }

    /**
     * @return list<int>
     */
    private function listingIds(string $query): array
    {
        return collect($this->getJson('/api/v1/products'.$query)->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_default_listing_uses_the_recommended_order(): void
    {
        $p = $this->catalog();

        $this->assertSame($this->recommended($p), $this->listingIds(''));
        $this->assertSame($this->recommended($p), $this->listingIds('?sort=recommended'));
    }

    public function test_newest_is_in_stock_then_highest_id_and_accepts_both_names(): void
    {
        $p = $this->catalog();
        $newest = [
            $p['boschDear']->id, $p['opelZero']->id, $p['opelCheap']->id,
            $p['opelDear']->id, $p['boschCheap']->id,
            $p['opelOut']->id,
        ];

        $this->assertSame($newest, $this->listingIds('?sort=new_arrival'));
        $this->assertSame($newest, $this->listingIds('?sort=newest'));
    }

    public function test_category_page_uses_the_recommended_order(): void
    {
        $p = $this->catalog();

        $ids = collect($this->getJson('/api/v1/category-pages/power-tools/angle-grinder')->assertOk()->json('data.products'))
            ->pluck('id')->all();

        $this->assertSame($this->recommended($p), $ids);
    }

    public function test_price_sorts_ignore_brand_and_break_ties_by_id(): void
    {
        $a = $this->priced('B-200', $this->bosch, 200);
        $b = $this->priced('O-200', $this->opel, 200);
        $c = $this->priced('B-50', $this->bosch, 50);

        $this->assertSame([$c->id, $b->id, $a->id], $this->listingIds('?sort=price_low_to_high'));
        $this->assertSame([$b->id, $a->id, $c->id], $this->listingIds('?sort=price_high_to_low'));
    }

    public function test_search_is_not_brand_ordered(): void
    {
        $bosch = $this->priced('B-700', $this->bosch, 700, name: 'Grinder Pro');
        $opel = $this->priced('O-100', $this->opel, 100, name: 'Grinder Pro');

        // Equal relevance and stock: newest first, OPEL gets no lift.
        $this->assertSame([$opel->id, $bosch->id], $this->listingIds('?q=Grinder%20Pro'));
        $this->assertSame([$opel->id, $bosch->id], $this->listingIds('?q=Grinder%20Pro&sort=recommended'));
        $this->assertSame([$opel->id, $bosch->id], $this->listingIds('?q=Grinder%20Pro&sort=price_low_to_high'));
        $this->assertSame([$bosch->id, $opel->id], $this->listingIds('?q=Grinder%20Pro&sort=price_high_to_low'));

        $later = $this->priced('B-800', $this->bosch, 800, name: 'Grinder Pro');
        $this->assertSame([$later->id, $opel->id, $bosch->id], $this->listingIds('?q=Grinder%20Pro'));
    }

    public function test_saved_product_sort_order_has_no_effect_and_cannot_be_set(): void
    {
        $p = $this->catalog();
        ProductOverride::query()->create(['product_id' => $p['boschDear']->id, 'sort_order' => 1]);

        $this->assertSame($this->recommended($p), $this->listingIds(''));

        $admin = Admin::factory()->super()->create(['email' => 'order-admin@example.com']);
        $token = $admin->createToken('opel-b2c-admin', ['admin'])->plainTextToken;
        $path = '/api/v1/admin/catalog/products/'.$p['opelCheap']->id;
        $version = (int) $this->withToken($token)->getJson($path)->json('version');

        $this->withToken($token)->putJson($path, ['expected_version' => $version, 'fields' => ['sort_order' => 1]])
            ->assertStatus(422);
    }
}
