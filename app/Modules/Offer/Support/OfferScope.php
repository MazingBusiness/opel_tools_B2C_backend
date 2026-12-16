<?php

namespace App\Modules\Offer\Support;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Models\OfferTarget;

/**
 * Which products one offer reaches, with category targets expanded to their
 * subcategories. Used by both PriceService (matches) and OfferSql (toSql), so
 * PHP and SQL share one expanded id list.
 */
final readonly class OfferScope
{
    /**
     * @param  array<string, list<int>>  $include  target type => ids
     * @param  array<string, list<int>>  $exclude  target type => ids
     */
    private function __construct(
        public int $offerId,
        private bool $all,
        private array $include,
        private array $exclude,
    ) {}

    /**
     * @param  array<int, list<int>>  $childrenByParent  category id => child category ids
     */
    public static function fromOffer(Offer $offer, array $childrenByParent): self
    {
        $include = [];
        $exclude = [];
        foreach ($offer->targets as $target) {
            /** @var OfferTarget $target */
            $type = $target->target_type->value;
            $ids = $target->target_type === TargetType::Category
                ? self::withDescendants((int) $target->target_id, $childrenByParent)
                : [(int) $target->target_id];
            if ($target->excluded) {
                $exclude[$type] = [...($exclude[$type] ?? []), ...$ids];
            } else {
                $include[$type] = [...($include[$type] ?? []), ...$ids];
            }
        }

        // An unsaved offer (admin preview) has no id; 0 never matches a real offer.
        return new self((int) ($offer->id ?? 0), $offer->applies_to === Offer::APPLIES_ALL, $include, $exclude);
    }

    public function matches(Product $product): bool
    {
        $ids = self::productIds($product);

        return ! self::hit($this->exclude, $ids) && ($this->all || self::hit($this->include, $ids));
    }

    /** SQL condition on a products row aliased `$p`. Ids are ints we built. */
    public function toSql(string $p): string
    {
        $include = $this->all ? '1 = 1' : self::sqlHit($this->include, $p);
        $exclude = self::sqlHit($this->exclude, $p);

        return "({$include} and not {$exclude})";
    }

    /** @return array<string, int|null> */
    private static function productIds(Product $product): array
    {
        return [
            TargetType::Product->value => (int) $product->id,
            TargetType::Category->value => $product->category_id === null ? null : (int) $product->category_id,
            TargetType::Group->value => $product->group_id === null ? null : (int) $product->group_id,
            TargetType::Brand->value => $product->brand_id === null ? null : (int) $product->brand_id,
        ];
    }

    /**
     * @param  array<string, list<int>>  $sets
     * @param  array<string, int|null>  $ids
     */
    private static function hit(array $sets, array $ids): bool
    {
        foreach ($sets as $type => $list) {
            if ($ids[$type] !== null && in_array($ids[$type], $list, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, list<int>>  $sets */
    private static function sqlHit(array $sets, string $p): string
    {
        $columns = [
            TargetType::Product->value => 'id',
            TargetType::Category->value => 'category_id',
            TargetType::Group->value => 'group_id',
            TargetType::Brand->value => 'brand_id',
        ];
        $parts = [];
        foreach ($sets as $type => $list) {
            $parts[] = "{$p}.{$columns[$type]} in (".implode(', ', array_map('intval', array_unique($list))).')';
        }

        return $parts === [] ? '(1 = 0)' : '('.implode(' or ', $parts).')';
    }

    /** @return array<int, list<int>> parent category id => child ids */
    public static function childrenMap(): array
    {
        $children = [];
        foreach (Category::query()->whereNotNull('parent_id')->get(['id', 'parent_id']) as $c) {
            $children[(int) $c->parent_id][] = (int) $c->id;
        }

        return $children;
    }

    /**
     * @param  array<int, list<int>>  $childrenByParent
     * @return list<int>
     */
    public static function withDescendants(int $id, array $childrenByParent): array
    {
        $ids = [$id];
        $frontier = [$id];
        while ($frontier !== []) {
            $next = [];
            foreach ($frontier as $parent) {
                foreach ($childrenByParent[$parent] ?? [] as $child) {
                    if (! in_array($child, $ids, true)) {
                        $ids[] = $child;
                        $next[] = $child;
                    }
                }
            }
            $frontier = $next;
        }

        return $ids;
    }
}
