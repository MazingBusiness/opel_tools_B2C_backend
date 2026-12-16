<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Http\Requests\SaveAdminOfferRequest;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\CatalogSearch;
use App\Modules\Catalog\Support\CategoryImages;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Models\OfferAuditLog;
use App\Modules\Offer\Models\OfferTarget;
use App\Modules\Offer\Services\OfferPreview;
use App\Modules\Offer\Support\OfferScope;
use App\Modules\Offer\Support\OfferState;
use App\Modules\Offer\Support\OfferStatus;
use App\Modules\Offer\Support\OfferType;
use App\Modules\Offer\Support\TargetType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Offers admin: list, whole-record saves (version-guarded, 409), state actions,
 * preview, and the target picker. Every change lands in offer_audit_logs.
 */
class AdminOfferController extends Controller
{
    private const LOOKUP_PER_PAGE = 50;

    /** Fields whose change moves prices on a live offer. */
    private const PRICING_FIELDS = ['type', 'discount_type', 'discount_value', 'discount_cap', 'applies_to', 'starts_at', 'ends_at', 'priority', 'min_quantity', 'new_customers_only', 'allow_below_b2b', 'targets'];

    private const TYPE_LABELS = [
        'product_discount' => 'Product discount',
        'category_brand_sale' => 'Category / brand sale',
        'deal_of_the_day' => 'Deal of the day',
        'coupon' => 'Coupon',
        'combo' => 'Combo',
        'buy_x_get_y' => 'Buy X get Y',
        'bulk' => 'Bulk pricing',
        'cart_value' => 'Cart value offer',
        'campaign' => 'Campaign',
        'payment_offer' => 'Payment offer',
        'clearance' => 'Clearance',
    ];

    public function __construct(
        private readonly OfferPreview $preview,
        private readonly CatalogSearch $search,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(OfferStatus::class)],
            'type' => ['nullable', Rule::enum(OfferType::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $now = now()->utc()->format('Y-m-d H:i:s');

        $query = Offer::query()
            ->withCount('targets')
            ->addSelect(['orders_count' => DB::table('order_items')
                ->selectRaw('count(distinct order_id)')
                ->whereColumn('order_items.offer_id', 'offers.id')])
            ->when($data['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when(filled($data['q'] ?? null), fn (Builder $q) => $q->where('name', 'like', '%'.addcslashes(trim($data['q']), '%_\\').'%'))
            ->when($data['status'] ?? null, fn (Builder $q, string $status) => $this->whereStatus($q, OfferStatus::from($status), $now))
            ->orderByDesc('id');

        $page = $query->paginate((int) ($data['per_page'] ?? 20))->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (Offer $o): array => $this->row($o))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'types' => $this->types(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->find($id))]);
    }

    public function store(SaveAdminOfferRequest $request): JsonResponse
    {
        $offer = DB::transaction(function () use ($request): Offer {
            $offer = Offer::query()->create($request->offerAttributes() + ['state' => OfferState::Draft->value, 'version' => 1]);
            $offer->targets()->createMany($request->targetRows());
            OfferAuditLog::record($offer, $request->user()?->id, 'created', $this->snapshot($offer->load('targets')));

            return $offer;
        });

        return response()->json(['data' => $this->detail($offer)], Response::HTTP_CREATED);
    }

    public function update(SaveAdminOfferRequest $request, int $id): JsonResponse
    {
        $extra = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'confirm_live' => ['boolean'],
        ]);

        return DB::transaction(function () use ($request, $id, $extra): JsonResponse {
            $offer = Offer::query()->with('targets')->lockForUpdate()->find($id);
            abort_if($offer === null, Response::HTTP_NOT_FOUND, 'Not found.');
            $status = $offer->statusAt(now());
            if ($status === OfferStatus::Ended) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Ended offers cannot be edited. Duplicate it instead.');
            }
            if ($offer->version !== (int) $extra['expected_version']) {
                return response()->json([
                    'message' => 'This offer was changed elsewhere after you opened it. Reload to get the latest version, then re-apply your edits.',
                    'reason' => 'version_conflict',
                    'current' => $this->detail($offer),
                ], Response::HTTP_CONFLICT);
            }

            $draft = $this->draft($request, $offer);
            $before = $this->snapshot($offer);
            $after = $this->snapshot($draft);
            $changes = $this->diff($before, $after);

            // Live before or after the save: rescheduling a Scheduled offer to now also changes prices.
            $goesLive = $status === OfferStatus::Live || $draft->statusAt(now()) === OfferStatus::Live;
            if ($goesLive && ! ($extra['confirm_live'] ?? false)
                && array_intersect(array_keys($changes), self::PRICING_FIELDS) !== []) {
                return response()->json([
                    'message' => 'This offer is live. Saving changes prices on the storefront immediately.',
                    'reason' => 'confirm_live',
                    'changes' => $changes,
                    'preview' => $this->preview->for($draft),
                ], Response::HTTP_CONFLICT);
            }

            if ($changes !== []) {
                $offer->fill($request->offerAttributes() + ['version' => $offer->version + 1])->save();
                $offer->targets()->delete();
                $offer->targets()->createMany($request->targetRows());
                OfferAuditLog::record($offer, $request->user()?->id, 'updated', $changes);
            }

            return response()->json(['data' => $this->detail($offer->fresh())]);
        });
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        $source = $this->find($id);

        $copy = DB::transaction(function () use ($request, $source): Offer {
            $copy = $source->replicate(['version'])->fill([
                'name' => Str::limit('Copy of '.$source->name, 120, ''),
                'state' => OfferState::Draft->value,
                'starts_at' => null,
                'ends_at' => null,
                'version' => 1,
            ]);
            $copy->save();
            $copy->targets()->createMany($source->targets->map(fn (OfferTarget $t): array => [
                'target_type' => $t->target_type->value,
                'target_id' => $t->target_id,
                'excluded' => $t->excluded,
            ])->all());
            OfferAuditLog::record($copy, $request->user()?->id, 'duplicated', ['from_offer_id' => $source->id]);

            return $copy;
        });

        return response()->json(['data' => $this->detail($copy)], Response::HTTP_CREATED);
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, 'activated', [OfferStatus::Draft], OfferState::Active);
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, 'paused', [OfferStatus::Live, OfferStatus::Scheduled], OfferState::Paused);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, 'resumed', [OfferStatus::Paused], OfferState::Active);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, 'ended', [OfferStatus::Live, OfferStatus::Scheduled, OfferStatus::Paused], OfferState::Ended);
    }

    public function preview(SaveAdminOfferRequest $request): JsonResponse
    {
        $extra = $request->validate(['offer_id' => ['nullable', 'integer']]);
        $offer = isset($extra['offer_id']) ? Offer::query()->find($extra['offer_id']) : null;

        return response()->json(['data' => $this->preview->for($this->draft($request, $offer))]);
    }

    /** Target picker: products by name / part number (optionally within a category tree), categories, groups, brands. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(TargetType::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $categoryId = isset($data['category_id']) ? (int) $data['category_id'] : null;

        $page = match (TargetType::from($data['type'])) {
            TargetType::Product => $this->productLookup($q, $categoryId),
            TargetType::Category => Category::query()->with('parent:id,name', 'categoryGroup:id,name')
                ->when($q !== '', fn (Builder $c) => $c->where('name', 'like', $like))
                ->orderBy('name')->paginate(self::LOOKUP_PER_PAGE)
                ->through(fn (Category $c): array => $this->categoryLabel($c)),
            TargetType::Group => CategoryGroup::query()
                ->when($q !== '', fn (Builder $g) => $g->where('name', 'like', $like))
                ->orderBy('name')->paginate(self::LOOKUP_PER_PAGE)
                ->through(fn (CategoryGroup $g): array => ['id' => (int) $g->id, 'name' => (string) $g->name]),
            TargetType::Brand => Brand::query()
                ->when($q !== '', fn (Builder $b) => $b->where('name', 'like', $like))
                ->orderBy('name')->paginate(self::LOOKUP_PER_PAGE)
                ->through(fn (Brand $b): array => ['id' => (int) $b->id, 'name' => (string) $b->name, 'image' => CategoryImages::httpsUrl($b->logo)]),
        };

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function productLookup(string $q, ?int $categoryId): LengthAwarePaginator
    {
        if (mb_strlen($q) < 2 && $categoryId === null) {
            return new LengthAwarePaginator([], 0, self::LOOKUP_PER_PAGE);
        }
        $categories = $categoryId === null ? [] : OfferScope::withDescendants($categoryId, OfferScope::childrenMap());

        return $this->search->baseQuery(['q' => $q, 'categories' => $categories])
            ->with(['defaultVariant', 'brand:id,name', 'category:id,name'])
            ->orderByDesc('products.id')
            ->paginate(self::LOOKUP_PER_PAGE)
            ->through(fn (Product $p): array => $this->productLabel($p));
    }

    /** @param  list<OfferStatus>  $from */
    private function transition(Request $request, int $id, string $action, array $from, OfferState $to): JsonResponse
    {
        return DB::transaction(function () use ($request, $id, $action, $from, $to): JsonResponse {
            $offer = Offer::query()->lockForUpdate()->find($id);
            abort_if($offer === null, Response::HTTP_NOT_FOUND, 'Not found.');
            $status = $offer->statusAt(now());
            if (! in_array($status, $from, true)) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, "A {$status->value} offer cannot be {$action}.");
            }
            if ($to === OfferState::Active && $offer->ends_at !== null && $offer->ends_at->lte(now())) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'The end date has passed. Change the schedule first.');
            }

            $old = $offer->state->value;
            $offer->fill(['state' => $to->value, 'version' => $offer->version + 1])->save();
            OfferAuditLog::record($offer, $request->user()?->id, $action, ['state' => [$old, $to->value]]);

            return response()->json(['data' => $this->detail($offer->fresh())]);
        });
    }

    /** The offer as the request would leave it, unsaved, with its targets loaded. */
    private function draft(SaveAdminOfferRequest $request, ?Offer $base): Offer
    {
        $draft = ($base?->replicate() ?? new Offer)->fill($request->offerAttributes());
        if ($base !== null) {
            $draft->setAttribute('id', $base->id);
        }
        $draft->setRelation('targets', collect($request->targetRows())->map(fn (array $t): OfferTarget => new OfferTarget($t)));

        return $draft;
    }

    /** @param  Builder<Offer>  $q */
    private function whereStatus(Builder $q, OfferStatus $status, string $now): void
    {
        $active = fn (Builder $b) => $b->where('state', OfferState::Active->value);
        $notOver = fn (Builder $b) => $b->where(fn (Builder $e) => $e->whereNull('ends_at')->orWhere('ends_at', '>', $now));

        match ($status) {
            OfferStatus::Draft => $q->where('state', OfferState::Draft->value),
            OfferStatus::Paused => $q->where('state', OfferState::Paused->value),
            OfferStatus::Ended => $q->where(fn (Builder $b) => $b->where('state', OfferState::Ended->value)
                ->orWhere(fn (Builder $a) => $active($a)->where('ends_at', '<=', $now))),
            OfferStatus::Scheduled => $notOver($active($q)->where('starts_at', '>', $now)),
            OfferStatus::Live => $notOver($active($q)->where(fn (Builder $s) => $s->whereNull('starts_at')->orWhere('starts_at', '<=', $now))),
        };
    }

    private function find(int $id): Offer
    {
        $offer = Offer::query()->with('targets')->find($id);
        abort_if($offer === null, Response::HTTP_NOT_FOUND, 'Not found.');

        return $offer;
    }

    /** @return array<string, mixed> */
    private function row(Offer $o): array
    {
        return [
            'id' => (int) $o->id,
            'name' => (string) $o->name,
            'type' => $o->type->value,
            'status' => $o->statusAt(now())->value,
            'discount_type' => $o->discount_type->value,
            'discount_value' => (string) $o->discount_value,
            'discount_cap' => $o->discount_cap === null ? null : (string) $o->discount_cap,
            'applies_to' => $o->applies_to,
            'starts_at' => $o->starts_at?->toIso8601ZuluString(),
            'ends_at' => $o->ends_at?->toIso8601ZuluString(),
            'priority' => (int) $o->priority,
            'min_quantity' => $o->min_quantity === null ? null : (int) $o->min_quantity,
            'new_customers_only' => (bool) $o->new_customers_only,
            'allow_below_b2b' => (bool) $o->allow_below_b2b,
            'badge_text' => $o->badge_text,
            'orders_count' => (int) ($o->orders_count ?? 0),
            'targets_count' => (int) ($o->targets_count ?? $o->targets()->count()),
            'version' => (int) $o->version,
            'updated_at' => $o->updated_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Offer $o): array
    {
        $o->loadMissing('targets');
        $o->orders_count = DB::table('order_items')->where('offer_id', $o->id)->distinct()->count('order_id');

        return $this->row($o) + [
            'image_url' => $o->image_url,
            'terms' => $o->terms,
            'targets' => $this->labelledTargets($o),
            'audit' => $o->auditLogs()->with('actor:id,name')->orderByDesc('id')->limit(30)->get()
                ->map(fn (OfferAuditLog $l): array => [
                    'action' => $l->action,
                    'actor' => $l->actor?->name,
                    'changes' => $l->changes,
                    'at' => $l->created_at?->toIso8601ZuluString(),
                ])->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function labelledTargets(Offer $o): array
    {
        $ids = fn (TargetType $t): array => $o->targets->where('target_type', $t)->pluck('target_id')->all();
        $labels = [
            TargetType::Product->value => Product::query()->with(['defaultVariant', 'brand:id,name', 'category:id,name'])
                ->whereIn('id', $ids(TargetType::Product))->get()->mapWithKeys(fn (Product $p) => [$p->id => $this->productLabel($p)]),
            TargetType::Category->value => Category::query()->with('parent:id,name', 'categoryGroup:id,name')
                ->whereIn('id', $ids(TargetType::Category))->get()->mapWithKeys(fn (Category $c) => [$c->id => $this->categoryLabel($c)]),
            TargetType::Group->value => CategoryGroup::query()->whereIn('id', $ids(TargetType::Group))->get()
                ->mapWithKeys(fn (CategoryGroup $g) => [$g->id => ['id' => (int) $g->id, 'name' => (string) $g->name]]),
            TargetType::Brand->value => Brand::query()->whereIn('id', $ids(TargetType::Brand))->get()
                ->mapWithKeys(fn (Brand $b) => [$b->id => ['id' => (int) $b->id, 'name' => (string) $b->name]]),
        ];

        return $o->targets->map(fn (OfferTarget $t): array => [
            'target_type' => $t->target_type->value,
            'target_id' => $t->target_id,
            'excluded' => $t->excluded,
            'label' => $labels[$t->target_type->value]->get($t->target_id) ?? ['id' => $t->target_id, 'name' => 'Missing #'.$t->target_id],
        ])->values()->all();
    }

    /** Comparable view of the editable fields, for diffs and the audit log. @return array<string, mixed> */
    private function snapshot(Offer $o): array
    {
        return [
            'name' => $o->name,
            'type' => $o->type->value,
            'discount_type' => $o->discount_type->value,
            'discount_value' => (string) $o->discount_value,
            'discount_cap' => $o->discount_cap === null ? null : (string) $o->discount_cap,
            'applies_to' => $o->applies_to,
            'starts_at' => $o->starts_at?->utc()->format('Y-m-d H:i:s'),
            'ends_at' => $o->ends_at?->utc()->format('Y-m-d H:i:s'),
            'priority' => (int) $o->priority,
            'min_quantity' => $o->min_quantity === null ? null : (int) $o->min_quantity,
            'new_customers_only' => (bool) $o->new_customers_only,
            'allow_below_b2b' => (bool) $o->allow_below_b2b,
            'badge_text' => $o->badge_text,
            'image_url' => $o->image_url,
            'terms' => $o->terms,
            'targets' => $o->targets
                ->map(fn (OfferTarget $t): string => ($t->excluded ? 'exclude ' : '').$t->target_type->value.':'.$t->target_id)
                ->sort()->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $field => $value) {
            if ($before[$field] !== $value) {
                $changes[$field] = [$before[$field], $value];
            }
        }

        return $changes;
    }

    /** @return list<array{value: string, label: string, available: bool}> */
    private function types(): array
    {
        $available = OfferType::productLevelActiveValues();

        return array_map(fn (OfferType $t): array => [
            'value' => $t->value,
            'label' => self::TYPE_LABELS[$t->value],
            'available' => in_array($t->value, $available, true),
        ], OfferType::cases());
    }

    /** @return array<string, mixed> */
    private function productLabel(Product $p): array
    {
        return [
            'id' => (int) $p->id,
            'name' => (string) $p->name,
            'part_no' => $p->defaultVariant?->part_no,
            'brand' => $p->brand?->name,
            'category' => $p->category?->name,
            'image' => CategoryImages::httpsUrl($p->thumbnail_img),
        ];
    }

    /** @return array<string, mixed> */
    private function categoryLabel(Category $c): array
    {
        return [
            'id' => (int) $c->id,
            'name' => (string) $c->name,
            'parent' => $c->parent?->name,
            'group' => $c->categoryGroup?->name,
        ];
    }
}
