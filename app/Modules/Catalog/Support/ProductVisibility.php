<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Why a product is or isn't on the storefront. Exactly one reason per product,
 * checked in this order (same order as the admin list pill). Visible is
 * Product::scopePublished; the other cases partition the rest.
 */
enum ProductVisibility: string
{
    case Visible = 'visible';
    case HiddenByAdmin = 'hidden_admin';
    case HiddenViaParent = 'hidden_parent';
    case NoImage = 'no_image';
    case OffInB2b = 'off_b2b';

    public function label(): string
    {
        return match ($this) {
            self::Visible => 'Visible',
            self::HiddenByAdmin => 'Hidden (admin)',
            self::HiddenViaParent => 'Hidden via parent',
            self::NoImage => 'No image',
            self::OffInB2b => 'Off in B2B',
        };
    }

    public static function of(Product $p): self
    {
        return match (true) {
            $p->isHiddenByOverride() => self::HiddenByAdmin,
            $p->hiddenOnStorefront() => self::HiddenViaParent,
            ! $p->hasUsableImage() => self::NoImage,
            ! ((bool) $p->b2bValue('published') && (bool) $p->approved) => self::OffInB2b,
            default => self::Visible,
        };
    }

    /**
     * @param  Builder<Product>  $query
     */
    public function constrain(Builder $query): void
    {
        $adminHidden = fn (Builder $o) => $o->where('hidden', true);
        $notAdminHidden = fn (Builder $q) => $q->whereDoesntHave('catalogOverride', $adminHidden);
        $notParentHidden = fn (Builder $q) => $q->whereNot(fn (Builder $w) => self::parentHidden($w));

        match ($this) {
            self::Visible => $query->published(),
            self::HiddenByAdmin => $query->whereHas('catalogOverride', $adminHidden),
            self::HiddenViaParent => $query->tap($notAdminHidden)->where(fn (Builder $w) => self::parentHidden($w)),
            self::NoImage => $query->tap($notAdminHidden)->tap($notParentHidden)->withoutUsableImage(),
            self::OffInB2b => $query->tap($notAdminHidden)->tap($notParentHidden)->hasUsableImage()
                ->whereNot(fn (Builder $w) => $w->where($query->qualifyColumn('published'), true)
                    ->where($query->qualifyColumn('approved'), true)),
        };
    }

    /**
     * @param  Builder<Product>  $query
     */
    private static function parentHidden(Builder $query): void
    {
        $categories = CatalogVisibility::hiddenCategoryIds();
        $groups = CatalogVisibility::hiddenGroupIds();

        if ($categories === [] && $groups === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->when($categories !== [], fn (Builder $q) => $q->orWhereIn($q->qualifyColumn('category_id'), $categories))
            ->when($groups !== [], fn (Builder $q) => $q->orWhereIn($q->qualifyColumn('group_id'), $groups));
    }
}
