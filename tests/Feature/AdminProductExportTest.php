<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Admin\Services\ProductExport;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;

class AdminProductExportTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private CategoryGroup $group;

    private Category $top;

    private Category $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = Admin::factory()->super()->create()->createToken('opel-b2c-admin', ['admin'])->plainTextToken;
        $this->group = CategoryGroup::factory()->create(['name' => 'POWER TOOLS']);
        $this->top = Category::factory()->create(['name' => 'DRILLS', 'category_group_id' => $this->group->id]);
        $this->sub = Category::factory()->create(['name' => 'IMPACT DRILLS', 'category_group_id' => $this->group->id, 'parent_id' => $this->top->id]);
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token);
    }

    private function product(string $part, array $attrs = [], float $price = 100, int $stock = 5, ?Category $category = null): Product
    {
        $category ??= $this->sub;
        $p = Product::factory()->create([
            'group_id' => $category->category_group_id, 'category_id' => $category->id, ...$attrs,
        ]);
        $p->defaultVariant->update(['part_no' => $part, 'unit_price' => $price, 'current_stock' => $stock]);

        return $p;
    }

    private function hide(string $entity, int $id): void
    {
        $version = (int) $this->asAdmin()->getJson("/api/v1/admin/catalog/$entity/$id")->json('version');
        $this->asAdmin()->putJson("/api/v1/admin/catalog/$entity/$id", ['expected_version' => $version, 'fields' => ['hidden' => true]])->assertOk();
    }

    /** @return list<list<mixed>> */
    private function sheet(TestResponse $res, string $format = 'xlsx'): array
    {
        $res->assertOk();
        $reader = $format === 'csv' ? new CsvReader : new XlsxReader;
        $reader->open($res->baseResponse->getFile()->getPathname());
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        return $rows;
    }

    /** @return array<string, string> part no => visibility */
    private function visibilityByPart(array $rows): array
    {
        return collect(array_slice($rows, 1))->mapWithKeys(fn (array $r) => [$r[1] => $r[9]])->all();
    }

    public function test_xlsx_has_fixed_columns_typed_cells_and_effective_values(): void
    {
        $brand = Brand::factory()->create(['name' => 'OPEL']);
        $p = $this->product('00123', ['name' => '=HYPERLINK("x")', 'brand_id' => $brand->id], 1499.5, 7);

        $rows = $this->sheet($this->asAdmin()->get('/api/v1/admin/catalog/products/export'));

        // Storefront price (pricing logic applied), not the raw B2B number.
        $this->assertSame((float) $this->asAdmin()->getJson('/api/v1/admin/catalog/products')->json('data.0.unit_price'), $rows[1][7]);
        $this->assertSame(ProductExport::HEADERS, $rows[0]);
        $this->assertSame(
            [$p->id, '00123', '=HYPERLINK("x")', 'OPEL', 'POWER TOOLS', 'DRILLS', 'IMPACT DRILLS', (float) $p->defaultVariant->fresh()->unit_price, 7, 'Visible'],
            $rows[1],
        );

        $top = $this->product('TOP-1', [], 10, 0, $this->top);
        $row = collect($this->sheet($this->asAdmin()->get('/api/v1/admin/catalog/products/export')))->firstWhere(0, $top->id);
        $this->assertSame(['DRILLS', null], [$row[5], $row[6] === '' ? null : $row[6]]);
    }

    public function test_csv_guards_formula_cells_and_keeps_text(): void
    {
        $this->product('00123', ['name' => '=cmd|calc']);
        $this->product('-55', ['name' => '@SUM(A1)']);

        $res = $this->asAdmin()->get('/api/v1/admin/catalog/products/export?format=csv');
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringEndsWith('.csv', $res->headers->get('Content-Disposition'));
        $rows = $this->sheet($res, 'csv');

        $this->assertSame(['00123', "'=cmd|calc"], [$rows[1][1], $rows[1][2]]);
        $this->assertSame(["'-55", "'@SUM(A1)"], [$rows[2][1], $rows[2][2]]);
    }

    public function test_visibility_column_partitions_products_and_visible_matches_storefront(): void
    {
        $other = CategoryGroup::factory()->create();
        $otherCat = Category::factory()->create(['category_group_id' => $other->id]);

        $this->product('VIS');
        $admin = $this->product('ADMIN');
        $this->product('PARENT', [], 100, 5, $otherCat);
        $this->product('NOIMG', ['thumbnail_img' => null, 'photos' => []]);
        $this->product('OFF', ['published' => false]);
        $this->product('OFF-HIDDEN', ['published' => false]);
        $this->hide('products', $admin->id);
        $this->hide('products', Product::query()->whereHas('defaultVariant', fn ($v) => $v->where('part_no', 'OFF-HIDDEN'))->value('id'));
        $this->hide('groups', $other->id);

        $all = $this->visibilityByPart($this->sheet($this->asAdmin()->get('/api/v1/admin/catalog/products/export')));
        $this->assertEquals([
            'VIS' => 'Visible', 'ADMIN' => 'Hidden (admin)', 'PARENT' => 'Hidden via parent',
            'NOIMG' => 'No image', 'OFF' => 'Off in B2B', 'OFF-HIDDEN' => 'Hidden (admin)',
        ], $all);

        $storefront = Product::query()->published()->with('defaultVariant')->get()->pluck('defaultVariant.part_no')->all();
        $this->assertSame($storefront, array_keys(array_filter($all, fn ($v) => $v === 'Visible')));

        foreach (['visible', 'hidden_admin', 'hidden_parent', 'no_image', 'off_b2b'] as $key) {
            $label = ProductVisibility::from($key)->label();
            $got = $this->visibilityByPart($this->sheet($this->asAdmin()->get("/api/v1/admin/catalog/products/export?visibility=$key")));
            $this->assertSame(array_keys(array_filter($all, fn ($v) => $v === $label)), array_keys($got), $key);
            $this->assertSame(
                count($got),
                $this->asAdmin()->getJson("/api/v1/admin/catalog/products?visibility=$key")->json('meta.total'),
                "list count for $key",
            );
        }

        $notVisible = $this->visibilityByPart($this->sheet($this->asAdmin()->get('/api/v1/admin/catalog/products/export?visibility=not_visible')));
        $this->assertEqualsCanonicalizing(['ADMIN', 'PARENT', 'NOIMG', 'OFF', 'OFF-HIDDEN'], array_keys($notVisible));
    }

    public function test_filters_brand_category_tree_stock_price_and_edits(): void
    {
        $opel = Brand::factory()->create(['name' => 'OPEL']);
        $a = $this->product('A', ['brand_id' => $opel->id], 100, 5, $this->top);
        $b = $this->product('B', [], 0, 0);
        $c = $this->product('C', [], 50, 0, Category::factory()->create(['category_group_id' => $this->group->id]));
        $version = (int) $this->asAdmin()->getJson("/api/v1/admin/catalog/products/{$c->id}")->json('version');
        $this->asAdmin()->putJson("/api/v1/admin/catalog/products/{$c->id}", ['expected_version' => $version, 'fields' => ['name' => 'Edited']])->assertOk();

        $parts = fn (string $qs) => array_keys($this->visibilityByPart($this->sheet($this->asAdmin()->get("/api/v1/admin/catalog/products/export?$qs"))));

        $this->assertSame(['A'], $parts("brand_id={$opel->id}"));
        $this->assertSame(['A', 'B'], $parts("category_id={$this->top->id}"));
        $this->assertSame(['B'], $parts("category_id={$this->sub->id}"));
        $this->assertSame(['A'], $parts('stock=in'));
        $this->assertSame(['B', 'C'], $parts('stock=out'));
        $this->assertSame(['A', 'C'], $parts('price=priced'));
        $this->assertSame(['B'], $parts('price=unpriced'));
        $this->assertSame(['C'], $parts('edits=edited'));
        $this->assertSame(['A', 'B'], $parts('edits=unedited'));
        $this->assertSame(['C'], $parts('q=Edited'));
        $this->assertSame([], $parts("brand_id={$opel->id}&stock=out"));

        $this->asAdmin()->getJson('/api/v1/admin/catalog/products/export?format=pdf')->assertUnprocessable();
    }

    public function test_options_and_auth(): void
    {
        $this->product('A');
        $this->asAdmin()->getJson('/api/v1/admin/catalog/products/export/options')->assertOk()
            ->assertJsonPath('groups.0.name', 'POWER TOOLS')
            ->assertJsonFragment(['name' => 'IMPACT DRILLS', 'parent_id' => $this->top->id, 'group_id' => $this->group->id])
            ->assertJsonCount(1, 'brands');

        $this->app['auth']->forgetGuards();
        $this->withToken('')->getJson('/api/v1/admin/catalog/products/export')->assertUnauthorized();
        $limited = Admin::factory()->limited(['orders'], ['KOLKATA'])->create()->createToken('x', ['admin'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($limited)->getJson('/api/v1/admin/catalog/products/export')->assertForbidden();
    }
}
