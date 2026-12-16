<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Http\Resources\ProductListResource;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\HomeLayout;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Support\CatalogCache;
use App\Modules\Catalog\Support\CatalogSort;
use App\Modules\Catalog\Support\CategoryImages;
use App\Modules\Offer\Services\PriceService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Homepage = admin layout (or the default: one band per visible group),
 * resolved against live catalog data. Bands show published, not admin-hidden
 * products with an effective price above zero; out-of-stock ones only after every
 * in-stock one.
 *
 * Cached per CatalogCache version, so a sync, an override save or a layout
 * save all refresh it.
 */
class HomePage
{
    public const TYPES = ['hero', 'category_band', 'banner_row'];

    public const DEFAULT_PRODUCT_LIMIT = 12;

    private const TTL = 600;

    private const BRAND_LIMIT = 8;

    public const FEATURED_CATEGORY_LIMIT = 8;

    /** Brand shown first in band products (then other brands), cheapest first. */
    public function __construct(private readonly CatalogSearch $search) {}

    /**
     * @return array{sections: list<array<string, mixed>>}
     */
    public function resolve(): array
    {
        return Cache::remember(CatalogCache::key('home'), app(PriceService::class)->secondsUntilNextBoundary(self::TTL), fn (): array => [
            'sections' => $this->build($this->configuredSections()),
        ]);
    }

    /**
     * Saved layout sections, or the default layout when nothing is saved.
     *
     * @return list<array<string, mixed>>
     */
    public function configuredSections(): array
    {
        $layout = HomeLayout::query()->find(HomeLayout::ROW_ID);

        return $layout !== null ? array_values($layout->sections) : $this->defaultSections();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function defaultSections(): array
    {
        $groups = CatalogSort::byAdminOrder(CategoryGroup::query()->visible()->orderBy('name')->get());

        return $groups->map(fn (CategoryGroup $group): array => [
            'id' => 'group-'.$group->id,
            'type' => 'category_band',
            'hidden' => false,
            'group_id' => (int) $group->id,
            'title' => null,
            'product_limit' => self::DEFAULT_PRODUCT_LIMIT,
            'pinned_part_nos' => [],
            'show_brands' => true,
            'brands' => [],
            'categories' => [],
        ])->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    private function build(array $sections): array
    {
        $out = [];

        foreach ($sections as $section) {
            if (! empty($section['hidden'])) {
                continue;
            }

            $resolved = match ($section['type'] ?? null) {
                'hero' => $this->hero($section),
                'category_band' => $this->band($section),
                'banner_row' => $this->bannerRow($section),
                default => null,
            };

            if ($resolved !== null) {
                $out[] = $resolved;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>|null
     */
    private function hero(array $section): ?array
    {
        $slides = array_values(array_map(fn (array $s): array => [
            'image_url' => (string) $s['image_url'],
            'link_url' => $s['link_url'] ?? null,
        ], $section['slides'] ?? []));

        return $slides === [] ? null : [
            'id' => (string) $section['id'],
            'type' => 'hero',
            'slides' => $slides,
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>|null
     */
    private function bannerRow(array $section): ?array
    {
        $keys = ['eyebrow', 'title', 'subtitle', 'badge', 'cta_label', 'href', 'image_url', 'tone'];
        $banners = array_values(array_map(
            fn (array $b): array => array_merge(array_fill_keys($keys, null), array_intersect_key($b, array_flip($keys))),
            $section['banners'] ?? [],
        ));

        return $banners === [] ? null : [
            'id' => (string) $section['id'],
            'type' => 'banner_row',
            'banners' => $banners,
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>|null
     */
    private function band(array $section): ?array
    {
        $group = CategoryGroup::query()->visible()->find((int) ($section['group_id'] ?? 0));
        if ($group === null) {
            return null;
        }

        $facets = $this->search->facets($this->search->baseQuery(['cat_groups' => [$group->id]]));
        $featured = $this->featuredCategories($group, (array) ($section['categories'] ?? []), $facets['categories'] ?? []);

        $limit = max(1, min(24, (int) ($section['product_limit'] ?? self::DEFAULT_PRODUCT_LIMIT)));
        $pinned = $this->pinnedProducts((array) ($section['pinned_part_nos'] ?? []))->take($limit);
        $fill = $this->fillProducts(
            $group,
            $limit - $pinned->count(),
            $pinned->pluck('id')->all(),
            $this->withDescendants(array_column($featured, 'id')),
        );

        $products = $pinned->concat($fill)->unique('id')->take($limit)->values();
        if ($products->isEmpty()) {
            return null;
        }

        $groupProductsHref = '/products?group='.rawurlencode((string) $group->slug);

        return [
            'id' => (string) $section['id'],
            'type' => 'category_band',
            'title' => filled($section['title'] ?? null) ? (string) $section['title'] : (string) $group->name,
            'group' => ['id' => (int) $group->id, 'name' => (string) $group->name, 'slug' => (string) $group->slug],
            'view_all_href' => '/category/'.rawurlencode((string) $group->slug),
            'brands' => ($section['show_brands'] ?? true)
                ? $this->brands((array) ($section['brands'] ?? []), $facets['brands'] ?? [], $groupProductsHref)
                : [],
            'featured_categories' => $featured,
            'products' => ProductListResource::collection($products)->resolve(),
        ];
    }

    /**
     * Group products after pins: in stock first, then OPEL products from the band's
     * shown categories, then the shared recommended order (OPEL, price low to high).
     * Products with a zero or missing effective price are left out.
     *
     * @param  list<int>  $excludeIds
     * @param  list<int>  $featuredCategoryIds  shown categories plus their sub-categories
     * @return Collection<int, Product>
     */
    private function fillProducts(CategoryGroup $group, int $take, array $excludeIds, array $featuredCategoryIds): Collection
    {
        if ($take <= 0) {
            return collect();
        }

        $query = $this->search->baseQuery(['cat_groups' => [$group->id]])
            ->whereRaw('coalesce('.CatalogSearch::defaultPriceSql().', 0) > 0')
            ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('products.id', $excludeIds));

        $this->search->orderInStockFirst($query);
        if ($featuredCategoryIds !== []) {
            $marks = implode(',', array_fill(0, count($featuredCategoryIds), '?'));
            $query->orderByRaw(
                "case when products.category_id in ({$marks}) and products.brand_id = (select id from brands where slug = ? limit 1) then 0 else 1 end",
                [...$featuredCategoryIds, CatalogSearch::PRIORITY_BRAND_SLUG],
            );
        }
        $this->search->orderRecommended($query);

        return collect($this->search->withListData($query)->limit($take)->get()->all());
    }

    /**
     * Pinned part numbers in pin order; unknown, unsellable, unpriced or out-of-stock pins are dropped
     * (an out-of-stock pin can still show in the fill, after in-stock products).
     *
     * @param  array<int, mixed>  $partNos
     * @return Collection<int, Product>
     */
    private function pinnedProducts(array $partNos): Collection
    {
        $partNos = array_values(array_unique(array_filter(array_map(
            fn ($p): string => trim((string) $p),
            $partNos,
        ))));
        if ($partNos === []) {
            return collect();
        }

        $productIdByPart = ProductVariant::query()
            ->whereIn('part_no', $partNos)
            ->pluck('product_id', 'part_no');

        $order = collect($partNos)
            ->map(fn (string $p) => $productIdByPart[$p] ?? null)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();
        if ($order->isEmpty()) {
            return collect();
        }

        $products = $this->search
            ->withListData($this->search->baseQuery(['in_stock' => true]))
            ->whereRaw('coalesce('.CatalogSearch::defaultPriceSql().', 0) > 0')
            ->whereIn('products.id', $order->all())
            ->get()
            ->keyBy('id');

        return $order->map(fn (int $id) => $products->get($id))->filter()->values();
    }

    /**
     * Admin-picked brands (in pick order, optional https image override), else the
     * brands with the most products in the band. Picks that are inactive or have no
     * products in the band are skipped; if none survive, the automatic list is used.
     *
     * @param  array<int, mixed>  $picked
     * @param  list<array{id: int, count: int}>  $facet
     * @return list<array<string, mixed>>
     */
    private function brands(array $picked, array $facet, string $groupHref): array
    {
        $counts = collect($facet)->sortByDesc('count')->pluck('count', 'id');
        if ($counts->isEmpty()) {
            return [];
        }

        $images = $this->pickedImages($picked);
        $find = fn (Collection $ids): Collection => $this->inOrder(
            $ids,
            Brand::query()
                ->where('is_active', true)
                ->where('slug', '!=', 'unbranded')
                ->whereIn('id', $ids->all())
                ->get(),
        )->take(self::BRAND_LIMIT);

        $selected = $find($images->keys()->filter(fn (int $id): bool => $counts->has($id))->values());
        if ($selected->isEmpty()) {
            $selected = $find($counts->keys()->map(fn ($id): int => (int) $id));
        }

        return $selected
            ->map(fn (Brand $b): array => [
                'id' => (int) $b->id,
                'name' => (string) $b->name,
                'slug' => (string) $b->slug,
                'logo' => $images->get((int) $b->id) ?? CategoryImages::httpsUrl($b->logo),
                'href' => $groupHref.'&brand='.rawurlencode((string) $b->slug),
            ])
            ->values()
            ->all();
    }

    /**
     * Admin-picked categories (in pick order, optional https image override), else the
     * busiest visible categories in the group. Default image: admin banner, else a
     * product thumbnail. Same skip and fallback rules as brands.
     *
     * @param  array<int, mixed>  $picked
     * @param  list<array{id: int, count: int}>  $facet
     * @return list<array<string, mixed>>
     */
    private function featuredCategories(CategoryGroup $group, array $picked, array $facet): array
    {
        $counts = collect($facet)->sortByDesc('count')->pluck('count', 'id');
        if ($counts->isEmpty()) {
            return [];
        }

        $overrides = $this->pickedImages($picked);
        $find = fn (Collection $ids): Collection => $this->inOrder(
            $ids,
            Category::query()
                ->visible()
                ->where('category_group_id', $group->id)
                ->whereIn('id', $ids->all())
                ->get(),
        )->take(self::FEATURED_CATEGORY_LIMIT);

        $selected = $find($overrides->keys()->filter(fn (int $id): bool => $counts->has($id))->values());
        if ($selected->isEmpty()) {
            $selected = $find($counts->keys()->map(fn ($id): int => (int) $id));
        }

        $images = CategoryImages::forCategories($selected, $this->search);

        return $selected
            ->map(fn (Category $c): array => [
                'id' => (int) $c->id,
                'name' => (string) $c->name,
                'slug' => (string) $c->slug,
                'image_url' => $overrides->get((int) $c->id) ?? $images[$c->id] ?? null,
                'href' => '/category/'.rawurlencode((string) $group->slug).'/'.rawurlencode((string) $c->slug),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function withDescendants(array $ids): array
    {
        $frontier = $ids;
        while ($frontier !== []) {
            $frontier = array_values(array_diff(
                Category::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($v): int => (int) $v)->all(),
                $ids,
            ));
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    /**
     * Saved picks as id => https image override (or null), in pick order.
     *
     * @param  array<int, mixed>  $picked
     * @return Collection<int, string|null>
     */
    private function pickedImages(array $picked): Collection
    {
        return collect($picked)
            ->filter(fn ($p): bool => is_array($p) && (int) ($p['id'] ?? 0) > 0)
            ->mapWithKeys(fn (array $p): array => [(int) $p['id'] => CategoryImages::httpsUrl($p['image_url'] ?? null)]);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, int>  $ids
     * @param  iterable<int, TModel>  $models
     * @return Collection<int, TModel>
     */
    private function inOrder(Collection $ids, iterable $models): Collection
    {
        $byId = collect($models)->keyBy(fn ($m): int => (int) $m->getKey());

        return $ids->map(fn (int $id) => $byId->get($id))->filter()->values();
    }
}
