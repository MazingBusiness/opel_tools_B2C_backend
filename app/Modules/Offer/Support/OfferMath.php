<?php

namespace App\Modules\Offer\Support;

/**
 * Discount arithmetic in integer paise, rounding half up. OfferSql::discountCentsSql()
 * is the SQL twin and must stay in step with this.
 */
final class OfferMath
{
    /** No offer takes a price below ₹1. */
    public const FLOOR_CENTS = 100;

    public static function toCents(string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public static function discountCents(int $baseCents, DiscountType $type, int $valueCents, ?int $capCents, ?int $floorCents = null): int
    {
        // Never below Rs 1; the B2B floor (when the offer may not go below B2B) can raise it.
        $floor = max(self::FLOOR_CENTS, $floorCents ?? self::FLOOR_CENTS);
        if ($baseCents <= $floor) {
            return 0;
        }

        $raw = match ($type) {
            // valueCents is the percentage x 100 (12.50% -> 1250).
            DiscountType::Percentage => (int) round($baseCents * $valueCents / 10000),
            DiscountType::Flat => $valueCents,
            DiscountType::SpecialPrice => $baseCents - $valueCents,
        };

        if ($capCents !== null && $raw > $capCents) {
            $raw = $capCents;
        }

        return max(0, min($raw, $baseCents - $floor));
    }
}
