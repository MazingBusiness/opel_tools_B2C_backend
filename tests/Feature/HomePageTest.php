<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Auth\Models\User;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;

    private CategoryGroup $power;

    private CategoryGroup $cordless;

    private Category $grinder;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = Admin::factory()->super()->create(['email' => 'home-admin@example.com']);
        $this->adminToken = $admin->createToken('opel-b2c-admin', ['admin'])->plainTextToken;

        $this->power = CategoryGroup::factory()->create(['name' => 'POWER TOOLS', 'slug' => 'power-tools']);
        $this->cordless = CategoryGroup::factory()->create(['name' => 'CORDLESS TOOLS', 'slug' => 'cordless-tools']);
        $this->grinder = Category::factory()->create(['name' => 'ANGLE GRINDER', 'slug' => 'angle-grinder', 'category_group_id' => $this->power->id]);
        Category::factory()->create(['name' => 'CORDLESS DRILL', 'slug' => 'cordless-drill', 'category_group_id' => $this->cordless->id]);
    }

    private function product(string $partNo, Category $category, int $stock = 5, array $attrs = []): Product
    {
        $product = Product::factory()->create(array_merge([
            'name' => 'Item '.$partNo,
            'category_id' => $category->id,
            'group_id' => $category->category_group_id,
        ], $attrs));
        $product->defaultVariant->update(['part_no' => $partNo, 'unit_price' => 1000, 'mrp' => 1000, 'list_price' => 1000, 'current_stock' => $stock]);

        return $product;
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->adminToken);
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     */
    private function saveLayout(array $sections, ?int $version = null): TestResponse
    {
        $version ??= (int) $this->asAdmin()->getJson('/api/v1/admin/home')->json('version');

        return $this->asAdmin()->putJson('/api/v1/admin/home', ['expected_version' => $version, 'sections' => $sections]);
    }

    private function band(CategoryGroup $group, array $extra = []): array
    {
        return array_merge(['id' => 'band-'.$group->id, 'type' => 'category_band', 'group_id' => $group->id], $extra);
    }

    public function test_default_layout_is_one_band_per_visible_group_with_out_of_stock_last(): void
    {
        $sellable = $this->product('PT-1', $this->grinder);
        $out = $this->product('PT-OUT', $this->grinder, 0);
        $this->product('PT-UNPUB', $this->grinder, 5, ['published' => false]);
        $hidden = $this->product('PT-HID', $this->grinder);
        $this->asAdmin()->putJson('/api/v1/admin/catalog/products/'.$hidden->id, ['expected_version' => 0, 'fields' => ['hidden' => true]])->assertOk();

        // Cordless group has no sellable products, so its band is skipped.
        $res = $this->getJson('/api/v1/home')->assertOk();
        $res->assertJsonCount(1, 'data.sections')
            ->assertJsonPath('data.sections.0.type', 'category_band')
            ->assertJsonPath('data.sections.0.title', 'POWER TOOLS')
            ->assertJsonPath('data.sections.0.view_all_href', '/category/power-tools')
            ->assertJsonCount(2, 'data.sections.0.products')
            ->assertJsonPath('data.sections.0.products.0.id', $sellable->id)
            ->assertJsonPath('data.sections.0.products.1.id', $out->id)
            ->assertJsonPath('data.sections.0.products.1.in_stock', false)
            ->assertJsonPath('data.sections.0.featured_categories.0.slug', 'angle-grinder')
            ->assertJsonPath('data.sections.0.featured_categories.0.href', '/category/power-tools/angle-grinder');

        $this->asAdmin()->getJson('/api/v1/admin/home')->assertOk()
            ->assertJsonPath('is_default', true)
            ->assertJsonPath('version', 0)
            ->assertJsonCount(2, 'sections');
    }

    public function test_pinned_part_nos_lead_in_order_and_bad_pins_are_dropped(): void
    {
        $a = $this->product('PIN-A', $this->grinder);
        $b = $this->product('PIN-B', $this->grinder);
        $out = $this->product('PIN-OUT', $this->grinder, 0);
        $newest = $this->product('AUTO-1', $this->grinder);

        $this->saveLayout([$this->band($this->power, [
            'pinned_part_nos' => ['PIN-B', 'NOPE', 'PIN-OUT', 'PIN-A'],
            'product_limit' => 4,
        ])])->assertOk();

        $ids = collect($this->getJson('/api/v1/home')->json('data.sections.0.products'))->pluck('id')->all();
        // An out-of-stock pin loses its lead spot but still shows, last.
        $this->assertSame([$b->id, $a->id, $newest->id, $out->id], $ids);
    }

    public function test_save_rejects_unsafe_urls_and_links(): void
    {
        $hero = fn (string $img, ?string $link) => [['id' => 'hero', 'type' => 'hero', 'slides' => [['image_url' => $img, 'link_url' => $link]]]];

        $this->saveLayout($hero('http://cdn.example.com/a.jpg', '/products'))->assertUnprocessable()
            ->assertJsonValidationErrors(['sections.0.slides.0.image_url']);
        $this->saveLayout($hero('data:image/png;base64,AAAA', '/products'))->assertUnprocessable();
        foreach (['javascript:alert(1)', '//evil.example', 'data:text/html,x', 'http://evil.example', '/x y'] as $bad) {
            $this->saveLayout($hero('https://cdn.example.com/a.jpg', $bad))->assertUnprocessable()
                ->assertJsonValidationErrors(['sections.0.slides.0.link_url']);
        }

        $this->saveLayout([['id' => 'row', 'type' => 'banner_row', 'banners' => [[
            'title' => 'Sale', 'href' => 'javascript:void(0)', 'image_url' => 'https://cdn.example.com/b.jpg',
        ]]]])->assertUnprocessable()->assertJsonValidationErrors(['sections.0.banners.0.href']);

        $this->saveLayout([$this->band($this->power, ['group_id' => 999999])])->assertUnprocessable();
        $this->saveLayout([$this->band($this->power), $this->band($this->power)])->assertUnprocessable();

        $this->saveLayout($hero('https://cdn.example.com/a.jpg', 'https://opel.example/offer'))->assertOk();
    }

    public function test_layout_save_is_version_guarded_bumps_cache_and_drives_home(): void
    {
        $this->product('PT-1', $this->grinder);
        $this->getJson('/api/v1/home')->assertJsonCount(1, 'data.sections'); // warm cache
        $before = CatalogCache::version();

        $layout = [
            ['id' => 'hero', 'type' => 'hero', 'slides' => [['image_url' => 'https://cdn.example.com/h.jpg', 'link_url' => '/products']]],
            $this->band($this->power, ['title' => 'Grinders & more', 'hidden' => false]),
            ['id' => 'row', 'type' => 'banner_row', 'hidden' => true, 'banners' => [[
                'title' => 'Hidden', 'href' => '/products', 'image_url' => 'https://cdn.example.com/b.jpg',
            ]]],
        ];

        $this->saveLayout($layout, 0)->assertOk()->assertJsonPath('version', 1)->assertJsonPath('is_default', false);
        $this->assertGreaterThan($before, CatalogCache::version());

        $this->getJson('/api/v1/home')->assertOk()
            ->assertJsonCount(2, 'data.sections')
            ->assertJsonPath('data.sections.0.type', 'hero')
            ->assertJsonPath('data.sections.1.title', 'Grinders & more');

        $bumped = CatalogCache::version();
        $this->saveLayout([], 0)->assertStatus(409)->assertJsonPath('current.version', 1);
        $this->assertSame($bumped, CatalogCache::version());

        // An empty saved layout is respected (no fallback to the default).
        $this->saveLayout([], 1)->assertOk()->assertJsonPath('version', 2);
        $this->getJson('/api/v1/home')->assertJsonCount(0, 'data.sections');
    }

    public function test_price_override_shows_on_home_without_a_layout_save(): void
    {
        $p = $this->product('PT-1', $this->grinder);
        $this->getJson('/api/v1/home')->assertJsonPath('data.sections.0.products.0.unit_price', '1100.00');

        $this->asAdmin()->putJson('/api/v1/admin/catalog/variants/'.$p->defaultVariant->id, [
            'expected_version' => 0, 'fields' => ['unit_price' => 900],
        ])->assertOk();

        $this->getJson('/api/v1/home')->assertJsonPath('data.sections.0.products.0.unit_price', '900.00');
    }

    public function test_admin_home_routes_need_an_admin(): void
    {
        $this->getJson('/api/v1/admin/home')->assertUnauthorized();
        $this->putJson('/api/v1/admin/home', ['expected_version' => 0, 'sections' => []])->assertUnauthorized();
        $this->getJson('/api/v1/admin/home/lookup?type=brand')->assertUnauthorized();

        $shopper = User::factory()->create();
        $token = $shopper->createToken('opel-b2c')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/admin/home')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->putJson('/api/v1/admin/home', ['expected_version' => 0, 'sections' => []])->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/admin/home/lookup?type=brand')->assertUnauthorized();
    }

    private function priced(string $partNo, Category $category, Brand $brand, float $price, int $stock = 5): Product
    {
        $p = $this->product($partNo, $category, $stock, ['brand_id' => $brand->id]);
        $p->defaultVariant->update(['unit_price' => $price]);

        return $p;
    }

    public function test_band_fill_is_opel_by_price_then_other_brands_hides_zero_price_and_puts_out_of_stock_last(): void
    {
        $opel = Brand::factory()->create(['name' => 'OPEL', 'slug' => 'opel']);
        $bosch = Brand::factory()->create(['name' => 'Bosch', 'slug' => 'bosch']);

        $boschCheap = $this->priced('B-100', $this->grinder, $bosch, 100);
        $opelDear = $this->priced('O-900', $this->grinder, $opel, 900);
        $opelCheap = $this->priced('O-300', $this->grinder, $opel, 300);
        $this->priced('O-0', $this->grinder, $opel, 0);
        $boschDear = $this->priced('B-500', $this->grinder, $bosch, 500);
        $opelOut = $this->priced('O-OUT', $this->grinder, $opel, 50, 0);
        $pin = $this->priced('B-PIN', $this->grinder, $bosch, 999);
        $this->priced('B-PIN-ZERO', $this->grinder, $bosch, 0);

        $this->saveLayout([$this->band($this->power, ['pinned_part_nos' => ['B-PIN-ZERO', 'B-PIN'], 'product_limit' => 10])])->assertOk();

        $ids = collect($this->getJson('/api/v1/home')->json('data.sections.0.products'))->pluck('id')->all();
        $this->assertSame([
            $pin->id,
            $opelCheap->id, $opelDear->id,
            $boschCheap->id, $boschDear->id,
            $opelOut->id,
        ], $ids);
    }

    public function test_band_fill_puts_opel_from_shown_categories_before_other_opel(): void
    {
        $opel = Brand::factory()->create(['name' => 'OPEL', 'slug' => 'opel']);
        $bosch = Brand::factory()->create(['name' => 'Bosch', 'slug' => 'bosch']);
        $saw = Category::factory()->create(['name' => 'SAW', 'slug' => 'saw', 'category_group_id' => $this->power->id]);
        $jigsaw = Category::factory()->create(['name' => 'JIGSAW', 'slug' => 'jigsaw', 'category_group_id' => $this->power->id, 'parent_id' => $saw->id]);

        $opelGrinder = $this->priced('O-G', $this->grinder, $opel, 100);
        $opelSaw = $this->priced('O-S', $saw, $opel, 900);
        $opelJigsaw = $this->priced('O-J', $jigsaw, $opel, 500);
        $boschSaw = $this->priced('B-S', $saw, $bosch, 50);
        $boschGrinder = $this->priced('B-G', $this->grinder, $bosch, 10);
        $opelSawOut = $this->priced('O-S-OUT', $saw, $opel, 1, 0);

        $this->saveLayout([$this->band($this->power, ['categories' => [['id' => $saw->id]], 'product_limit' => 10])])->assertOk();

        $ids = collect($this->getJson('/api/v1/home')->json('data.sections.0.products'))->pluck('id')->all();
        $this->assertSame([
            $opelJigsaw->id, $opelSaw->id,   // OPEL in shown category (incl. sub-category), cheapest first
            $opelGrinder->id,                 // other OPEL
            $boschGrinder->id, $boschSaw->id, // everything else by price
            $opelSawOut->id,                  // out of stock still last
        ], $ids);
    }

    public function test_picked_brands_and_categories_lead_with_image_overrides_and_fall_back_to_auto(): void
    {
        $opel = Brand::factory()->create(['name' => 'OPEL', 'slug' => 'opel', 'logo' => 'https://cdn.example.com/opel.png']);
        $bosch = Brand::factory()->create(['name' => 'Bosch', 'slug' => 'bosch']);
        $inactive = Brand::factory()->create(['name' => 'Old', 'slug' => 'old', 'is_active' => false]);
        $empty = Brand::factory()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere']);
        $saw = Category::factory()->create(['name' => 'SAW', 'slug' => 'saw', 'category_group_id' => $this->power->id]);

        // Bosch and grinder are the busiest, so they lead the automatic lists.
        $this->priced('B-1', $this->grinder, $bosch, 100);
        $this->priced('B-2', $this->grinder, $bosch, 100);
        $this->priced('O-1', $saw, $opel, 100);
        $this->priced('X-1', $saw, $inactive, 100);

        $auto = $this->getJson('/api/v1/home')->json('data.sections.0');
        $this->assertSame(['bosch', 'opel'], array_column($auto['brands'], 'slug'));
        $this->assertSame(['angle-grinder', 'saw'], array_column($auto['featured_categories'], 'slug'));

        $this->saveLayout([$this->band($this->power, [
            'brands' => [
                ['id' => $empty->id],
                ['id' => $opel->id, 'image_url' => 'https://cdn.example.com/opel-band.png'],
                ['id' => $inactive->id],
                ['id' => $bosch->id],
            ],
            'categories' => [['id' => $saw->id, 'image_url' => 'https://cdn.example.com/saw.png']],
        ])])->assertOk();

        $band = $this->getJson('/api/v1/home')->json('data.sections.0');
        $this->assertSame(['opel', 'bosch'], array_column($band['brands'], 'slug'));
        $this->assertSame('https://cdn.example.com/opel-band.png', $band['brands'][0]['logo']);
        $this->assertSame(['saw'], array_column($band['featured_categories'], 'slug'));
        $this->assertSame('https://cdn.example.com/saw.png', $band['featured_categories'][0]['image_url']);

        // Admin GET carries names for the picks and pins.
        $this->asAdmin()->getJson('/api/v1/admin/home')->assertOk()
            ->assertJsonPath('sections.0.brands.1.name', 'OPEL')
            ->assertJsonPath('sections.0.brands.1.image_url', 'https://cdn.example.com/opel-band.png')
            ->assertJsonPath('sections.0.categories.0.name', 'SAW');

        // Only unusable picks: back to automatic.
        $this->saveLayout([$this->band($this->power, ['brands' => [['id' => $empty->id]]])])->assertOk();
        $this->assertSame(['bosch', 'opel'], array_column($this->getJson('/api/v1/home')->json('data.sections.0.brands'), 'slug'));
    }

    public function test_band_can_hide_brands_and_show_up_to_eight_categories(): void
    {
        $bosch = Brand::factory()->create(['name' => 'Bosch', 'slug' => 'bosch']);
        $cats = Category::factory()->count(9)->create(['category_group_id' => $this->power->id]);
        foreach ($cats as $i => $c) {
            $this->priced('C-'.$i, $c, $bosch, 100);
        }

        $auto = $this->getJson('/api/v1/home')->json('data.sections.0');
        $this->assertSame(['bosch'], array_column($auto['brands'], 'slug'));
        $this->assertCount(8, $auto['featured_categories']);

        $this->saveLayout([$this->band($this->power, ['show_brands' => false, 'brands' => [['id' => $bosch->id]]])])->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/home')->json('data.sections.0.brands'));
        $this->asAdmin()->getJson('/api/v1/admin/home')->assertOk()
            ->assertJsonPath('sections.0.show_brands', false)
            ->assertJsonPath('sections.0.brands.0.id', $bosch->id);

        // Older saved layouts without the flag keep showing brands.
        $this->saveLayout([$this->band($this->power)])->assertOk();
        $this->asAdmin()->getJson('/api/v1/admin/home')->assertJsonPath('sections.0.show_brands', true);
        $this->assertSame(['bosch'], array_column($this->getJson('/api/v1/home')->json('data.sections.0.brands'), 'slug'));
    }

    public function test_save_rejects_foreign_category_http_images_and_too_many_picks(): void
    {
        $brand = Brand::factory()->create();
        $drill = Category::query()->where('slug', 'cordless-drill')->firstOrFail();

        $this->saveLayout([$this->band($this->power, ['categories' => [['id' => $drill->id]]])])->assertUnprocessable()
            ->assertJsonValidationErrors(['sections.0.categories.0.id']);
        $this->saveLayout([$this->band($this->power, ['brands' => [['id' => $brand->id, 'image_url' => 'http://cdn.example.com/a.png']]])])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.brands.0.image_url']);
        $this->saveLayout([$this->band($this->power, ['categories' => [['id' => $this->grinder->id, 'image_url' => 'javascript:x']]])])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.categories.0.image_url']);
        $nine = Category::factory()->count(9)->create(['category_group_id' => $this->power->id]);
        $this->saveLayout([$this->band($this->power, ['categories' => $nine->map(fn ($c) => ['id' => $c->id])->all()])])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.categories']);
        $this->saveLayout([$this->band($this->power, ['categories' => $nine->take(8)->map(fn ($c) => ['id' => $c->id])->values()->all()])])
            ->assertOk();
        $this->saveLayout([$this->band($this->power, ['brands' => [['id' => $brand->id], ['id' => $brand->id]]])])
            ->assertUnprocessable();
    }

    public function test_lookup_finds_products_brands_and_group_categories_capped_at_ten(): void
    {
        $opel = Brand::factory()->create(['name' => 'OPEL', 'slug' => 'opel']);
        $p = $this->priced('OP-AG-125', $this->grinder, $opel, 100);
        $p->update(['name' => 'Opel Angle Grinder 125mm']);
        foreach (range(1, 12) as $i) {
            $this->priced('GEN-'.$i, $this->grinder, $opel, 100);
        }

        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=product&q=OP-AG')->assertOk()
            ->assertJsonPath('data.0.part_no', 'OP-AG-125')
            ->assertJsonPath('data.0.brand', 'OPEL');
        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=product&q=angle grinder')->assertOk()
            ->assertJsonPath('data.0.id', $p->id);
        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=product&q=GEN')->assertOk()->assertJsonCount(10, 'data');
        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=product&q=G')->assertOk()->assertJsonCount(0, 'data');

        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=brand&q=ope')->assertOk()->assertJsonPath('data.0.name', 'OPEL');
        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=category&group_id='.$this->power->id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'ANGLE GRINDER');
        $this->asAdmin()->getJson('/api/v1/admin/home/lookup?type=nope')->assertUnprocessable();
    }
}
