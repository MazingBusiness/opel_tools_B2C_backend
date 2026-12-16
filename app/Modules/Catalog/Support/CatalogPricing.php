<?php

namespace App\Modules\Catalog\Support;

/**
 * The one effective-price function (storefront, cart, checkout).
 *
 *   effective = admin price override ?? pricingLogic(raw B2B price)
 *
 * pricingLogic() is the B2C markup on the raw B2B value (MRP + 10%).
 * An admin override is the final price and is not marked up again.
 * SQL paths (price filter / sort / facets in CatalogSearch) mirror this
 * with ProductVariant::effectivePriceSql() and must stay in sync.
 */
final class CatalogPricing
{
    public const MARKUP = 1.10;

    /** Display-only comparison price is selling / COMPARISON_DIVISOR (~24% off). */
    public const COMPARISON_DIVISOR = 0.76;

    /**
     * Crossed-out comparison price for storefront display. Not charged.
     *
     * If the effective MRP is above the selling price (an admin override
     * below MRP), the real MRP is used. Otherwise selling / 0.76, rounded
     * the same way as pricingLogic() (cents, then round, then / 100).
     */
    public static function comparisonPrice(?string $sellingPrice, ?string $mrp = null): ?string
    {
        if ($sellingPrice === null) {
            return null;
        }

        if ($mrp !== null && (float) $mrp > (float) $sellingPrice) {
            return number_format((float) $mrp, 2, '.', '');
        }

        $cents = (int) round((float) $sellingPrice * 100);

        return number_format((int) round($cents / self::COMPARISON_DIVISOR) / 100, 2, '.', '');
    }

    public static function effective(?string $b2bPrice, ?string $override): ?string
    {
        if ($override !== null) {
            return $override;
        }

        return $b2bPrice === null ? null : self::pricingLogic($b2bPrice);
    }

    public static function pricingLogic(string $b2bPrice): string
    {
        $cents = (int) round((float) $b2bPrice * 100);

        return number_format((int) round($cents * self::MARKUP) / 100, 2, '.', '');
    }

    /** SQL twin of pricingLogic() for a raw B2B price expression. */
    public static function pricingLogicSql(string $expression): string
    {
        // Integer-paise, same steps as pricingLogic(): round to paise, x 1.10, round half up.
        // round($expression * 1.10, 2) rounds a float that can sit just under x.xx5 (e.g. 4069.95 -> 4476.94).
        return "(round(round({$expression} * 100) * 1.10) / 100.0)";
    }
}
