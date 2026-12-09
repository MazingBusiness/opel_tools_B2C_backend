<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Admin\Services\ImportConflictException;
use App\Modules\Admin\Services\ProductVisibilityImport;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\Overrides\ProductOverride;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\PartNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Tests\TestCase;

class AdminProductImportTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = Admin::factory()->super()->create()->createToken('opel-b2c-admin', ['admin'])->plainTextToken;
        $group = CategoryGroup::factory()->create();
        $this->category = Category::factory()->create(['category_group_id' => $group->id]);
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token);
    }

    private function product(string $part, array $attrs = [], ?Category $category = null): Product
    {
        $category ??= $this->category;
        $p = Product::factory()->create(['group_id' => $category->category_group_id, 'category_id' => $category->id, ...$attrs]);
        $p->defaultVariant->update(['part_no' => $part, 'part_no_normalized' => PartNumber::normalize($part)]);

        return $p;
    }

    private function setHidden(string $entity, int $id, ?bool $hidden): void
    {
        $version = (int) $this->asAdmin()->getJson("/api/v1/admin/catalog/$entity/$id")->json('version');
        $this->asAdmin()->putJson("/api/v1/admin/catalog/$entity/$id", ['expected_version' => $version, 'fields' => ['hidden' => $hidden]])->assertOk();
    }

    private function adminHidden(Product $p): bool
    {
        return Product::query()->with('catalogOverride')->find($p->id)->isHiddenByOverride();
    }

    /** @param list<list<string>> $rows */
    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $w = new XlsxWriter;
        $w->openToFile($path);
        foreach ($rows as $r) {
            $w->addRow(Row::fromValues($r));
        }
        $w->close();

        return new UploadedFile($path, 'opel-products.xlsx', null, null, true);
    }

    private function import(UploadedFile $file, string $mode): TestResponse
    {
        return $this->asAdmin()->post('/api/v1/admin/catalog/products/import', ['file' => $file, 'mode' => $mode], ['Accept' => 'application/json']);
    }

    public function test_preview_then_apply_follows_the_hide_and_unhide_rules(): void
    {
        $vis = $this->product('VIS-1');
        $toShow = $this->product('ADM-1');
        $noImgAdmin = $this->product('ADM-2', ['thumbnail_img' => null, 'photos' => []]);
        $noImg = $this->product('NOIMG-1', ['thumbnail_img' => null, 'photos' => []]);
        $off = $this->product('OFF-1', ['published' => false]);
        $same = $this->product('VIS-2');
        foreach ([$toShow, $noImgAdmin] as $p) {
            $this->setHidden('products', $p->id, true);
        }

        $file = fn () => $this->xlsx([
            ['Product ID', 'Part No', 'Visibility'],
            ['1', 'vis-1', 'hidden'],          // hide (case-insensitive part no + value)
            ['2', 'ADM-1', 'Visible'],         // unhide
            ['3', 'ADM-2', 'Show'],            // unhide, note: still no image
            ['4', 'NOIMG-1', 'Visible'],       // ignored: not admin-hidden
            ['5', 'OFF-1', 'Off in B2B'],      // system label → unchanged
            ['6', 'VIS-2', 'Visible'],         // unchanged
            ['7', 'NOPE-9', 'Hide'],           // unknown
            ['8', 'VIS-2', 'Hide'],            // duplicate
            ['9', 'OFF-1', 'yes'],             // invalid value
        ]);

        $preview = $this->import($file(), 'preview')->assertOk()->assertJsonPath('applied', false);
        $this->assertSame(['rows' => 9, 'hide' => 1, 'unhide' => 2, 'unchanged' => 2, 'ignored' => 1, 'errors' => 3], $preview->json('summary'));
        $byLine = collect($preview->json('rows'))->keyBy('line');
        $this->assertSame('Unknown part number.', $byLine[8]['message']);
        $this->assertStringContainsString('row 7', $byLine[9]['message']);
        $this->assertStringContainsString('No image', $byLine[4]['message']);
        $this->assertStringContainsString('No image', $byLine[5]['message']);
        $this->assertFalse($this->adminHidden($vis), 'preview writes nothing');
        $this->assertTrue($this->adminHidden($toShow));

        $this->import($file(), 'apply')->assertOk()->assertJsonPath('applied', true);
        $this->assertTrue($this->adminHidden($vis));
        $this->assertFalse($this->adminHidden($toShow));
        $this->assertFalse($this->adminHidden($noImgAdmin));
        $this->assertFalse($this->adminHidden($noImg));
        $this->assertFalse($this->adminHidden($off));
        $this->assertFalse($this->adminHidden($same));
        $this->getJson("/api/v1/products/{$toShow->slug}")->assertOk();

        // Same file again: everything already applied.
        $again = $this->import($file(), 'preview')->json('summary');
        $this->assertSame([0, 0], [$again['hide'], $again['unhide']]);
    }

    public function test_reimporting_an_untouched_export_changes_nothing(): void
    {
        $parentGroup = CategoryGroup::factory()->create();
        $hiddenCat = Category::factory()->create(['category_group_id' => $parentGroup->id]);
        $a = $this->product('A-1');
        $this->product('B-1', [], $hiddenCat);
        $this->product('C-1', ['thumbnail_img' => null, 'photos' => []]);
        $this->setHidden('products', $a->id, true);
        $this->setHidden('groups', $parentGroup->id, true);

        foreach (['xlsx', 'csv'] as $format) {
            $export = $this->asAdmin()->get("/api/v1/admin/catalog/products/export?format=$format")->assertOk();
            $path = $export->baseResponse->getFile()->getPathname();
            $copy = tempnam(sys_get_temp_dir(), 'rt').".$format";
            copy($path, $copy);

            $summary = $this->import(new UploadedFile($copy, "opel-products.$format", null, null, true), 'apply')->assertOk()->json('summary');
            $this->assertSame(['rows' => 3, 'hide' => 0, 'unhide' => 0, 'unchanged' => 3, 'ignored' => 0, 'errors' => 0], $summary, $format);
        }
        $this->assertSame(1, ProductOverride::query()->where('hidden', true)->count());
    }

    public function test_trimmed_sheet_only_touches_listed_products(): void
    {
        $kept = collect(range(1, 5))->map(fn ($i) => $this->product("KEEP-$i"));
        $hide = $this->product('TRIM-1');
        $show = $this->product('TRIM-2');
        $this->setHidden('products', $show->id, true);
        $this->setHidden('products', $kept[0]->id, true);

        $summary = $this->import($this->xlsx([
            ['Visibility', 'Part No'],
            ['Hidden', 'TRIM-1'],
            ['Visible', 'TRIM-2'],
        ]), 'apply')->assertOk()->json('summary');

        $this->assertSame(['rows' => 2, 'hide' => 1, 'unhide' => 1, 'unchanged' => 0, 'ignored' => 0, 'errors' => 0], $summary);
        $this->assertTrue($this->adminHidden($hide));
        $this->assertFalse($this->adminHidden($show));
        $this->assertTrue($this->adminHidden($kept[0]), 'unlisted admin hide kept');
        $kept->slice(1)->each(fn ($p) => $this->assertFalse($this->adminHidden($p)));
    }

    public function test_apply_rolls_back_when_a_product_changed_after_planning(): void
    {
        $a = $this->product('RACE-1');
        $b = $this->product('RACE-2');
        $import = app(ProductVisibilityImport::class);
        $plan = $import->plan($this->xlsx([['Part No', 'Visibility'], ['RACE-1', 'Hide'], ['RACE-2', 'Hide']])->getPathname(), 'xlsx')['plan'];

        $this->setHidden('products', $b->id, false); // someone edits RACE-2 in between

        try {
            $import->apply($plan, null);
            $this->fail('expected a conflict');
        } catch (ImportConflictException) {
        }
        $this->assertFalse($this->adminHidden($a), 'nothing written');
        $this->assertFalse($this->adminHidden($b));
    }

    public function test_system_label_that_does_not_match_is_reported(): void
    {
        $this->product('VIS-9');
        $row = $this->import($this->xlsx([['Part No', 'Visibility'], ['VIS-9', 'No image']]), 'preview')
            ->assertOk()->assertJsonPath('summary.ignored', 1)->json('rows.0');
        $this->assertStringContainsString('it is Visible', $row['message']);
    }

    public function test_csv_with_formula_guard_and_numeric_part_numbers(): void
    {
        $p = $this->product('-55');
        $q = $this->product('12345');
        $path = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($path, "\u{FEFF}Visibility,Part No\nHide,'-55\nHide,12345\n");

        $this->import(new UploadedFile($path, 'x.csv', null, null, true), 'apply')->assertOk()->assertJsonPath('summary.hide', 2);
        $this->assertTrue($this->adminHidden($p));
        $this->assertTrue($this->adminHidden($q));
    }

    public function test_rejects_bad_files_and_needs_catalog_access(): void
    {
        $this->import($this->xlsx([['Part No', 'Name'], ['A', 'x']]), 'preview')
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $txt = UploadedFile::fake()->createWithContent('list.txt', "Part No,Visibility\n");
        $this->import($txt, 'preview')->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $broken = UploadedFile::fake()->createWithContent('broken.xlsx', 'not a zip');
        $this->import($broken, 'preview')->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $this->import($this->xlsx([['Part No', 'Visibility']]), 'nope')->assertUnprocessable()->assertJsonValidationErrors(['mode']);

        $this->import($this->xlsx([['Part No', 'Visibility'], ['', '']]), 'preview')
            ->assertUnprocessable()->assertJsonPath('errors.file.0', 'No product rows found under the header.');

        $limited = Admin::factory()->limited(['orders'], ['KOLKATA'])->create()->createToken('x', ['admin'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($limited)->post('/api/v1/admin/catalog/products/import', ['file' => $this->xlsx([['Part No', 'Visibility']]), 'mode' => 'preview'], ['Accept' => 'application/json'])
            ->assertForbidden();
    }
}
