<?php

namespace Tests\Feature;

use App\Modules\Admin\Models\Admin;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Models\OfferAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminOffersTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 06:00:00');
        $this->token = Admin::factory()->super()->create()->createToken('opel-b2c-admin', ['admin'])->plainTextToken;
    }

    private function asAdmin(?string $token = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->token);
    }

    /** B2B 100 -> base 110.00. */
    private function product(array $attrs = [], int $stock = 20): Product
    {
        $product = Product::factory()->create(['published' => true, 'approved' => true, ...$attrs]);
        $product->defaultVariant->update(['unit_price' => 100, 'list_price' => 100, 'mrp' => 100, 'current_stock' => $stock]);

        return $product->fresh();
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Winter sale',
            'type' => 'product_discount',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'applies_to' => 'targeted',
            'targets' => [],
            'priority' => 0,
            // Existing scenarios predate the B2B floor.
            'allow_below_b2b' => true,
            ...$overrides,
        ];
    }

    private function create(array $overrides = []): array
    {
        return $this->asAdmin()->postJson('/api/v1/admin/offers', $this->payload($overrides))
            ->assertCreated()->json('data');
    }

    public function test_requires_offers_module(): void
    {
        $this->getJson('/api/v1/admin/offers')->assertUnauthorized();

        $limited = Admin::factory()->limited(['seo'])->create()->createToken('t', ['admin'])->plainTextToken;
        $this->asAdmin($limited)->getJson('/api/v1/admin/offers')->assertForbidden();

        $allowed = Admin::factory()->limited(['offers'])->create()->createToken('t', ['admin'])->plainTextToken;
        $this->asAdmin($allowed)->getJson('/api/v1/admin/offers')->assertOk()
            ->assertJsonPath('meta.types.0.value', 'product_discount')
            ->assertJsonPath('meta.types.0.available', true)
            ->assertJsonPath('meta.types.10.value', 'clearance')
            ->assertJsonPath('meta.types.10.available', false);
    }

    public function test_server_rejects_invalid_offers(): void
    {
        $p = $this->product();
        $category = Category::query()->find($p->category_id);
        $t = [['target_type' => 'product', 'target_id' => $p->id]];
        $bad = fn (array $o) => $this->asAdmin()->postJson('/api/v1/admin/offers', $this->payload(['targets' => $t, ...$o]));

        $bad(['type' => 'clearance'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $bad(['type' => 'coupon'])->assertJsonValidationErrors('type');
        $bad(['min_order_value' => 500])->assertJsonValidationErrors('min_order_value');
        $bad(['per_customer_limit' => 1])->assertJsonValidationErrors('per_customer_limit');
        $bad(['min_quantity' => 0])->assertJsonValidationErrors('min_quantity');
        $bad(['discount_value' => 101])->assertJsonValidationErrors('discount_value');
        $bad(['discount_type' => 'flat', 'discount_cap' => 5])->assertJsonValidationErrors('discount_cap');
        $bad(['badge_text' => 'Thirteen char'])->assertJsonValidationErrors('badge_text');
        $bad(['image_url' => 'javascript:alert(1)'])->assertJsonValidationErrors('image_url');
        $bad(['starts_at' => '2026-12-20T10:00:00Z', 'ends_at' => '2026-12-19T10:00:00Z'])->assertJsonValidationErrors('ends_at');
        $bad(['targets' => []])->assertJsonValidationErrors('targets');
        $bad(['targets' => [['target_type' => 'product', 'target_id' => 999999]]])->assertJsonValidationErrors('targets');
        $bad(['targets' => [...$t, ...$t]])->assertJsonValidationErrors('targets');
        $bad(['applies_to' => 'all'])->assertJsonValidationErrors('targets');
        $bad(['discount_type' => 'special_price', 'discount_value' => 90, 'targets' => [['target_type' => 'category', 'target_id' => $category->id]]])
            ->assertJsonValidationErrors('discount_type');

        $this->assertSame(0, Offer::query()->count());
    }

    public function test_create_stores_utc_times_targets_and_audit_and_lists_with_filters(): void
    {
        $p = $this->product();
        $data = $this->create([
            'targets' => [['target_type' => 'product', 'target_id' => $p->id]],
            'starts_at' => '2026-12-20T09:30:00+05:30',
            'ends_at' => '2026-12-25T23:59:00+05:30',
            'badge_text' => '10% OFF',
            'image_url' => 'https://cdn.example.com/a.webp',
        ]);

        $this->assertSame('draft', $data['status']);
        $this->assertSame('2026-12-20T04:00:00Z', $data['starts_at']);
        $this->assertSame('2026-12-25T18:29:00Z', $data['ends_at']);
        $this->assertSame($p->name, $data['targets'][0]['label']['name']);
        $this->assertSame('created', $data['audit'][0]['action']);
        $this->assertSame(1, $data['version']);

        $this->create(['name' => 'Other', 'applies_to' => 'all']);

        $this->asAdmin()->getJson('/api/v1/admin/offers?status=draft')->assertOk()->assertJsonPath('meta.total', 2);
        $this->asAdmin()->getJson('/api/v1/admin/offers?q=winter')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.orders_count', 0);

        $this->asAdmin()->postJson("/api/v1/admin/offers/{$data['id']}/activate")->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->asAdmin()->getJson('/api/v1/admin/offers?status=scheduled')->assertJsonPath('meta.total', 1);
        Carbon::setTestNow('2026-12-21 00:00:00');
        $this->asAdmin()->getJson('/api/v1/admin/offers?status=live')->assertJsonPath('data.0.id', $data['id']);
        Carbon::setTestNow('2026-12-26 00:00:00');
        $this->asAdmin()->getJson('/api/v1/admin/offers?status=ended')->assertJsonPath('data.0.id', $data['id']);
    }

    public function test_stale_save_returns_409_and_unchanged_save_is_a_noop(): void
    {
        $data = $this->create(['applies_to' => 'all']);

        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", $this->payload(['applies_to' => 'all', 'expected_version' => 99]))
            ->assertConflict()->assertJsonPath('reason', 'version_conflict');

        $same = $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", $this->payload(['applies_to' => 'all', 'expected_version' => 1]))
            ->assertOk()->json('data');
        $this->assertSame(1, $same['version']);

        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", $this->payload(['applies_to' => 'all', 'name' => 'Renamed', 'expected_version' => 1]))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.name', 'Renamed');
    }

    public function test_live_pricing_edit_needs_confirm_and_audits_old_and_new_values(): void
    {
        $p = $this->product();
        $t = [['target_type' => 'product', 'target_id' => $p->id]];
        $data = $this->create(['targets' => $t]);
        $this->asAdmin()->postJson("/api/v1/admin/offers/{$data['id']}/activate")->assertJsonPath('data.status', 'live');
        $this->assertSame('99.00', $p->defaultVariant->priceQuote($p)->final);

        $edit = $this->payload(['targets' => $t, 'discount_value' => 20, 'expected_version' => 2]);
        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", $edit)
            ->assertConflict()
            ->assertJsonPath('reason', 'confirm_live')
            ->assertJsonPath('changes.discount_value', ['10.00', '20.00'])
            ->assertJsonPath('preview.products', 1)
            ->assertJsonPath('preview.sample.0.current_price', '99.00')
            ->assertJsonPath('preview.sample.0.offer_price', '88.00');
        $this->assertSame('99.00', $p->defaultVariant->priceQuote($p)->final);

        // Non-pricing edits on a live offer save without confirmation.
        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", $this->payload(['targets' => $t, 'terms' => 'T&C', 'expected_version' => 2]))
            ->assertOk()->assertJsonPath('data.version', 3);

        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", [...$edit, 'expected_version' => 3, 'confirm_live' => true])
            ->assertOk()->assertJsonPath('data.version', 4);
        $this->assertSame('88.00', $p->fresh()->defaultVariant->priceQuote($p->fresh())->final);

        $log = OfferAuditLog::query()->where('action', 'updated')->latest('id')->first();
        $this->assertSame(['10.00', '20.00'], $log->changes['discount_value']);
        $this->assertNotNull($log->actor_id);
    }

    public function test_time_without_offset_is_read_as_ist(): void
    {
        $data = $this->create(['applies_to' => 'all', 'starts_at' => '2026-12-20 10:00', 'ends_at' => '2026-12-20T23:00:00']);

        $this->assertSame('2026-12-20T04:30:00Z', $data['starts_at']);
        $this->assertSame('2026-12-20T17:30:00Z', $data['ends_at']);
    }

    public function test_rescheduling_a_scheduled_offer_to_now_needs_confirm(): void
    {
        Carbon::setTestNow('2026-12-15 06:00:00');
        $p = $this->product();
        $t = [['target_type' => 'product', 'target_id' => $p->id]];
        $data = $this->create(['targets' => $t, 'starts_at' => '2026-12-20T09:30:00+05:30']);
        $this->asAdmin()->postJson("/api/v1/admin/offers/{$data['id']}/activate")->assertJsonPath('data.status', 'scheduled');

        $edit = $this->payload(['targets' => $t, 'starts_at' => '2026-12-15T10:00:00+05:30', 'expected_version' => 2]);
        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", $edit)
            ->assertConflict()->assertJsonPath('reason', 'confirm_live');
        $this->assertSame('110.00', $p->fresh()->defaultVariant->priceQuote($p->fresh())->final);

        $this->asAdmin()->putJson("/api/v1/admin/offers/{$data['id']}", [...$edit, 'confirm_live' => true])
            ->assertOk()->assertJsonPath('data.status', 'live');
        $this->assertSame('99.00', $p->fresh()->defaultVariant->priceQuote($p->fresh())->final);
    }

    public function test_state_actions_follow_the_lifecycle(): void
    {
        $id = $this->create(['applies_to' => 'all'])['id'];
        $post = fn (string $action) => $this->asAdmin()->postJson("/api/v1/admin/offers/{$id}/{$action}");

        $post('pause')->assertUnprocessable();
        $post('resume')->assertUnprocessable();
        $post('end')->assertUnprocessable();
        $post('activate')->assertOk()->assertJsonPath('data.status', 'live');
        $post('activate')->assertUnprocessable();
        $post('pause')->assertOk()->assertJsonPath('data.status', 'paused');
        $post('resume')->assertOk()->assertJsonPath('data.status', 'live');
        $post('end')->assertOk()->assertJsonPath('data.status', 'ended');
        $post('resume')->assertUnprocessable();

        $this->asAdmin()->putJson("/api/v1/admin/offers/{$id}", $this->payload(['applies_to' => 'all', 'expected_version' => 5]))
            ->assertUnprocessable();

        $actions = OfferAuditLog::query()->where('offer_id', $id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['created', 'activated', 'paused', 'resumed', 'ended'], $actions);
    }

    public function test_activate_refuses_an_offer_whose_end_has_passed(): void
    {
        $id = $this->create(['applies_to' => 'all', 'starts_at' => '2026-12-01T00:00:00Z', 'ends_at' => '2026-12-10T00:00:00Z'])['id'];
        $this->asAdmin()->postJson("/api/v1/admin/offers/{$id}/activate")->assertUnprocessable();
    }

    public function test_duplicate_makes_an_undated_draft_with_the_same_targets(): void
    {
        $p = $this->product();
        $src = $this->create([
            'targets' => [['target_type' => 'product', 'target_id' => $p->id]],
            'starts_at' => '2026-12-20T00:00:00Z',
        ]);
        $this->asAdmin()->postJson("/api/v1/admin/offers/{$src['id']}/activate")->assertOk();

        $copy = $this->asAdmin()->postJson("/api/v1/admin/offers/{$src['id']}/duplicate")->assertCreated()->json('data');
        $this->assertSame('Copy of Winter sale', $copy['name']);
        $this->assertSame('draft', $copy['status']);
        $this->assertNull($copy['starts_at']);
        $this->assertSame($p->id, $copy['targets'][0]['target_id']);
        $this->assertSame('duplicated', $copy['audit'][0]['action']);
    }

    public function test_preview_counts_products_and_warns_on_stock_and_overlap(): void
    {
        $inStock = $this->product();
        $noStock = $this->product(['category_id' => $inStock->category_id], 0);

        $live = Offer::query()->create(['name' => 'Live one', 'type' => 'product_discount', 'state' => 'active', 'discount_type' => 'flat', 'discount_value' => 5, 'priority' => 3]);
        $live->targets()->create(['target_type' => 'product', 'target_id' => $inStock->id]);

        $res = $this->asAdmin()->postJson('/api/v1/admin/offers/preview', $this->payload([
            'type' => 'category_brand_sale',
            'targets' => [['target_type' => 'category', 'target_id' => $inStock->category_id]],
        ]))->assertOk()->json('data');

        $this->assertSame(2, $res['products']);
        $this->assertSame(1, $res['in_stock']);
        $overlap = collect($res['warnings'])->firstWhere('code', 'overlap');
        $this->assertSame($live->id, $overlap['offer_id']);
        $this->assertSame(1, $overlap['products']);

        $empty = $this->asAdmin()->postJson('/api/v1/admin/offers/preview', $this->payload([
            'targets' => [['target_type' => 'product', 'target_id' => $noStock->id]],
        ]))->json('data.warnings.0.code');
        $this->assertSame('no_stock', $empty);
        $this->assertSame(0, Offer::query()->where('name', 'Winter sale')->count());
    }

    public function test_product_lookup_pages_past_ten_and_searches_part_numbers_and_category_trees(): void
    {
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id, 'category_group_id' => $parent->category_group_id]);
        foreach (range(1, 55) as $i) {
            $this->product(['name' => "Drill bit {$i}", 'category_id' => $i % 2 ? $parent->id : $child->id]);
        }
        $other = $this->product(['name' => 'Hammer']);

        $page1 = $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=product&q=drill')->assertOk();
        $page1->assertJsonCount(50, 'data')->assertJsonPath('meta.total', 55)->assertJsonPath('meta.last_page', 2);
        $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=product&q=drill&page=2')->assertJsonCount(5, 'data');

        $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=product&category_id='.$parent->id)
            ->assertJsonPath('meta.total', 55);
        $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=product&category_id='.$child->id)
            ->assertJsonPath('meta.total', 27);

        $partNo = $other->defaultVariant->part_no;
        $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=product&q='.urlencode($partNo))
            ->assertJsonPath('data.0.id', $other->id)->assertJsonPath('data.0.part_no', $partNo);

        $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=product&q=d')->assertJsonCount(0, 'data');
        $this->asAdmin()->getJson('/api/v1/admin/offers/lookup?type=category&q='.urlencode($child->name))
            ->assertJsonPath('data.0.parent', $parent->name);
    }
}
