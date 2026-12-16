<?php

namespace App\Modules\Offer\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Support\OfferMath;

/**
 * Conditional offers (min quantity, new customer) a product page can advertise.
 * Candidates come from PriceService::cartCandidates(), the same live / targeting /
 * B2B-floor logic the cart uses. Only offers that beat the price shown now are listed.
 */
class ConditionalOfferList
{
    public function __construct(
        private readonly PriceService $prices,
        private readonly CartPricingService $cart,
    ) {}

    /**
     * @param  bool  $newCustomer  the viewer is logged in and a new customer; otherwise
     *                             new-customer offers are left out
     * @return list<array<string, mixed>>
     */
    public function for(ProductVariant $variant, ?Product $product = null, bool $newCustomer = false): array
    {
        $shown = $variant->priceQuote($product)->final;
        if ($shown === null) {
            return [];
        }
        $shownCents = OfferMath::toCents($shown);
        $candidates = $this->prices->cartCandidates($variant, $product);
        if ($candidates['base'] === null) {
            return [];
        }
        $baseCents = OfferMath::toCents($candidates['base']);

        $out = [];
        foreach ($candidates['offers'] as $c) {
            /** @var Offer $offer */
            $offer = $c['offer'];
            $priceCents = $baseCents - $c['discount'];
            if (! $offer->hasCartConditions() || $priceCents >= $shownCents) {
                continue;
            }
            if ($offer->new_customers_only && ! $newCustomer) {
                continue;
            }
            $out[] = [
                'id' => (int) $offer->id,
                'name' => (string) $offer->name,
                'min_quantity' => $offer->min_quantity === null ? null : (int) $offer->min_quantity,
                'new_customers_only' => (bool) $offer->new_customers_only,
                'discount_label' => self::label($candidates['base'], OfferMath::fromCents($priceCents), $offer, $variant->comparisonPrice()),
                'unit_price_when_met' => OfferMath::fromCents($priceCents),
            ];
        }

        return $out;
    }

    /**
     * Same percent the card / PDP shows for this price (PriceQuote option A): against the
     * struck compare_at, or the base price when there is none. Always "{N}% off".
     */
    private static function label(string $base, string $priceWhenMet, Offer $offer, ?string $comparisonPrice): string
    {
        $quote = new PriceQuote($base, $priceWhenMet, '0.00', $offer, [$offer]);
        $percent = $quote->displayPayload($comparisonPrice)['discount_percent'] ?? 0;

        return $percent.'% off';
    }
}
