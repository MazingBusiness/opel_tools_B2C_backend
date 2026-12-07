<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Http\Requests\UpdateAdminHomeRequest;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\HomeLayout;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Services\CatalogSearch;
use App\Modules\Catalog\Services\HomePage;
use App\Modules\Catalog\Support\CatalogCache;
use App\Modules\Catalog\Support\CatalogSort;
use App\Modules\Catalog\Support\CategoryImages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Homepage layout editor. One row, whole-layout saves, version-guarded (409).
 */
class AdminHomeController extends Controller
{
    private const LOOKUP_LIMIT = 10;

    public function __construct(
        private readonly HomePage $home,
        private readonly CatalogSearch $search,
    ) {}

    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    public function update(UpdateAdminHomeRequest $request): JsonResponse
    {
        $expected = (int) $request->validated('expected_version');
        $sections = $this->normalise($request->validated('sections') ?? []);
        $userId = $request->user()?->id;

        $saved = DB::transaction(function () use ($expected, $sections, $userId): bool {
            $row = HomeLayout::query()->lockForUpdate()->find(HomeLayout::ROW_ID);
            $current = $row?->version ?? 0;
            if ($current !== $expected) {
                return false;
            }

            HomeLayout::query()->updateOrCreate(['id' => HomeLayout::ROW_ID], [
                'sections' => $sections,
                'version' => $current + 1,
                'updated_by' => $userId,
            ]);

            return true;
        });

        if (! $saved) {
            return response()->json([
                'message' => 'The homepage was changed elsewhere (another tab or user) after you opened it. Reload to get the latest version, then re-apply your edits.',
                'current' => $this->payload(),
            ], Response::HTTP_CONFLICT);
        }

        CatalogCache::bump();

        return response()->json($this->payload());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $layout = HomeLayout::query()->find(HomeLayout::ROW_ID);
        $groups = CatalogSort::byAdminOrder(CategoryGroup::query()->orderBy('name')->get());
        $visible = CategoryGroup::query()->visible()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return [
            'version' => $layout?->version ?? 0,
            'is_default' => $layout === null,
            'updated_at' => $layout?->updated_at?->toIso8601String(),
            'sections' => $this->withLabels($this->home->configuredSections()),
            'groups' => $groups->map(fn (CategoryGroup $g): array => [
                'id' => (int) $g->id,
                'name' => (string) $g->name,
                'slug' => (string) $g->slug,
                'visible' => in_array((int) $g->id, $visible, true),
            ])->values()->all(),
            'tones' => UpdateAdminHomeRequest::TONES,
        ];
    }

    /**
     * Keep only each type's fields, with stable defaults.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    private function normalise(array $sections): array
    {
        return array_values(array_map(function (array $s): array {
            $base = ['id' => $s['id'], 'type' => $s['type'], 'hidden' => (bool) ($s['hidden'] ?? false)];

            return match ($s['type']) {
                'hero' => $base + ['slides' => array_values(array_map(fn (array $slide): array => [
                    'image_url' => $slide['image_url'],
                    'link_url' => $slide['link_url'] ?? null,
                ], $s['slides']))],
                'category_band' => $base + [
                    'group_id' => (int) $s['group_id'],
                    'title' => $s['title'] ?? null,
                    'product_limit' => (int) ($s['product_limit'] ?? HomePage::DEFAULT_PRODUCT_LIMIT),
                    'pinned_part_nos' => array_values(array_unique(array_filter(array_map(
                        fn ($p): string => trim((string) $p),
                        $s['pinned_part_nos'] ?? [],
                    )))),
                    'show_brands' => (bool) ($s['show_brands'] ?? true),
                    'brands' => $this->picks($s['brands'] ?? []),
                    'categories' => $this->picks($s['categories'] ?? []),
                ],
                'banner_row' => $base + ['banners' => array_values(array_map(fn (array $b): array => [
                    'eyebrow' => $b['eyebrow'] ?? null,
                    'title' => $b['title'],
                    'subtitle' => $b['subtitle'] ?? null,
                    'badge' => $b['badge'] ?? null,
                    'cta_label' => $b['cta_label'] ?? null,
                    'href' => $b['href'],
                    'image_url' => $b['image_url'],
                    'tone' => $b['tone'] ?? null,
                ], $s['banners']))],
            };
        }, $sections));
    }

    /**
     * Typeahead for the band editor: products (name or part number), brands, or a
     * group's categories. At most 10 rows.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['product', 'brand', 'category'])],
            'q' => ['nullable', 'string', 'max:100'],
            'group_id' => ['nullable', 'integer'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $groupId = isset($data['group_id']) ? (int) $data['group_id'] : null;

        $rows = match ($data['type']) {
            'product' => mb_strlen($q) < 2 ? [] : $this->search
                ->withListData($this->search->baseQuery(['q' => $q, 'cat_groups' => $groupId ? [$groupId] : []]))
                ->orderByDesc('products.id')
                ->limit(self::LOOKUP_LIMIT)
                ->get()
                ->map(fn (Product $p): array => $this->productLabel($p))
                ->all(),
            'brand' => Brand::query()
                ->where('is_active', true)
                ->where('slug', '!=', 'unbranded')
                ->when($q !== '', fn ($b) => $b->where('name', 'like', $like))
                ->orderBy('name')
                ->limit(self::LOOKUP_LIMIT)
                ->get()
                ->map(fn (Brand $b): array => $this->brandLabel($b))
                ->all(),
            'category' => $groupId === null ? [] : Category::query()
                ->where('category_group_id', $groupId)
                ->when($q !== '', fn ($c) => $c->where('name', 'like', $like))
                ->orderBy('name')
                ->limit(self::LOOKUP_LIMIT)
                ->get()
                ->map(fn (Category $c): array => $this->categoryLabel($c))
                ->all(),
        };

        return response()->json(['data' => array_values($rows)]);
    }

    /**
     * @return list<array{id: int, image_url: string|null}>
     */
    private function picks(mixed $picks): array
    {
        return collect(is_array($picks) ? $picks : [])
            ->map(fn (array $p): array => [
                'id' => (int) $p['id'],
                'image_url' => filled($p['image_url'] ?? null) ? (string) $p['image_url'] : null,
            ])
            ->unique('id')
            ->values()
            ->all();
    }

    /**
     * Admin-only display data for saved picks and pins (names, logos, thumbnails).
     *
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    private function withLabels(array $sections): array
    {
        $bands = collect($sections)->where('type', 'category_band');
        $brandIds = $bands->flatMap(fn ($s) => array_column($s['brands'] ?? [], 'id'))->unique()->all();
        $categoryIds = $bands->flatMap(fn ($s) => array_column($s['categories'] ?? [], 'id'))->unique()->all();
        $partNos = $bands->flatMap(fn ($s) => $s['pinned_part_nos'] ?? [])->unique()->values()->all();

        $brands = Brand::query()->whereIn('id', $brandIds)->get()->keyBy('id');
        $categories = Category::query()->whereIn('id', $categoryIds)->get()->keyBy('id');
        $variants = ProductVariant::query()->with('product')->whereIn('part_no', $partNos)->get()->keyBy('part_no');

        return array_map(function (array $s) use ($brands, $categories, $variants): array {
            if (($s['type'] ?? null) !== 'category_band') {
                return $s;
            }
            $label = fn (array $p, ?array $info): array => $p + ['name' => $info['name'] ?? 'Missing #'.$p['id'], 'image' => $info['image'] ?? null];

            $s['brands'] = array_map(fn (array $p): array => $label($p, $brands->has($p['id']) ? $this->brandLabel($brands[$p['id']]) : null), $s['brands'] ?? []);
            $s['categories'] = array_map(fn (array $p): array => $label($p, $categories->has($p['id']) ? $this->categoryLabel($categories[$p['id']]) : null), $s['categories'] ?? []);
            $s['pinned_products'] = array_map(function (string $partNo) use ($variants): array {
                $product = $variants->get($partNo)?->product;

                return ['part_no' => $partNo, 'name' => $product?->name, 'image' => CategoryImages::httpsUrl($product?->thumbnail_img)];
            }, $s['pinned_part_nos'] ?? []);

            return $s;
        }, $sections);
    }

    /** @return array<string, mixed> */
    private function productLabel(Product $p): array
    {
        return [
            'id' => (int) $p->id,
            'part_no' => $p->defaultVariant?->part_no,
            'name' => (string) $p->name,
            'brand' => $p->brand?->name,
            'image' => CategoryImages::httpsUrl($p->thumbnail_img),
            'in_stock' => (bool) $p->in_stock,
        ];
    }

    /** @return array<string, mixed> */
    private function brandLabel(Brand $b): array
    {
        return ['id' => (int) $b->id, 'name' => (string) $b->name, 'image' => CategoryImages::httpsUrl($b->logo)];
    }

    /** @return array<string, mixed> */
    private function categoryLabel(Category $c): array
    {
        return ['id' => (int) $c->id, 'name' => (string) $c->name, 'image' => CategoryImages::httpsUrl($c->banner)];
    }
}
