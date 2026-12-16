<?php

namespace App\Modules\Offer\Support;

use Carbon\CarbonInterface;

/**
 * SQL twin of PriceService for price filter / sort / facets. Offers are matched
 * live against the clock, so there is no derived price table to rebuild when
 * overrides, the B2B sync or a product's category / brand change.
 *
 * Mirrors Offer::scopePricingProducts(), OfferScope and
 * OfferMath::discountCents(); PriceParityTest checks they agree.
 */
final class OfferSql
{
    /**
     * Final price for a product_variants row: base minus the best eligible offer.
     *
     * @param  string  $baseSql  base price expression (rupees) for the row
     */
    /**
     * @param  array<int, OfferScope>  $scopes  live offers by id (PriceService::liveScopes())
     */
    public static function finalPriceSql(string $baseSql, string $variantTable, CarbonInterface $now, array $scopes): string
    {
        $baseCents = "round(({$baseSql}) * 100)";
        $discount = self::discountCentsSql($baseCents, $variantTable);
        $eligible = self::eligibleWhere($now);
        $matches = self::matchesWhere($variantTable, $scopes);

        $best = "(select {$discount} as offer_discount from offers o"
            ." where {$eligible} and {$matches} and {$discount} > 0"
            .' order by o.priority desc, offer_discount desc, o.id asc limit 1)';

        return "round(({$baseCents} - coalesce({$best}, 0)) / 100.0, 2)";
    }

    /** Discount in paise for offer row `o`. */
    private static function discountCentsSql(string $baseCents, string $variantTable): string
    {
        // B2B floor unless the offer allows going below B2B.
        $b2b = "round(coalesce({$variantTable}.unit_price, 0) * 100)";
        $floor = '(case when o.allow_below_b2b = 0 and '.$b2b.' > '.OfferMath::FLOOR_CENTS.' then '.$b2b.' else '.OfferMath::FLOOR_CENTS.' end)';
        $value = 'round(o.discount_value * 100)';
        $cap = 'round(o.discount_cap * 100)';

        $raw = 'case o.discount_type'
            ." when 'percentage' then round({$baseCents} * {$value} / 10000.0)"
            ." when 'flat' then {$value}"
            ." else {$baseCents} - {$value} end";

        $capped = "(case when o.discount_cap is not null and ({$raw}) > {$cap} then {$cap} else ({$raw}) end)";

        return "(case when {$baseCents} <= {$floor} then 0"
            ." when {$capped} > {$baseCents} - {$floor} then {$baseCents} - {$floor}"
            ." when {$capped} < 0 then 0 else {$capped} end)";
    }

    private static function eligibleWhere(CarbonInterface $now): string
    {
        // Formatted by us, never user input.
        $at = $now->copy()->utc()->format('Y-m-d H:i:s');
        $types = implode(', ', array_map(fn (string $t): string => "'{$t}'", OfferType::productLevelActiveValues()));
        $active = OfferState::Active->value;

        return "o.state = '{$active}' and o.type in ({$types})"
            ." and (o.starts_at is null or o.starts_at <= '{$at}')"
            ." and (o.ends_at is null or o.ends_at > '{$at}')"
            .' and o.min_order_value is null and o.min_quantity is null and o.new_customers_only = 0'
            .' and o.per_customer_limit is null and o.total_usage_limit is null';
    }

    /**
     * Only offers PriceService holds as live are considered, each with its own
     * expanded product scope.
     *
     * @param  array<int, OfferScope>  $scopes
     */
    private static function matchesWhere(string $variantTable, array $scopes): string
    {
        if ($scopes === []) {
            return '1 = 0';
        }

        $clauses = array_map(
            fn (OfferScope $s): string => "(o.id = {$s->offerId} and {$s->toSql('p')})",
            array_values($scopes),
        );

        return "exists (select 1 from products p where p.id = {$variantTable}.product_id and ("
            .implode(' or ', $clauses).'))';
    }
}
