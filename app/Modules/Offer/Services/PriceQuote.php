<?php

namespace App\Modules\Offer\Services;

use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Support\OfferMath;

/** One price result for cards, PDP, cart and checkout. Amounts are 2dp strings. */
final readonly class PriceQuote
{
    /**
     * @param  list<Offer>  $offers  every live offer matching the product, best first
     */
    public function __construct(
        public ?string $base,
        public ?string $final,
        public string $discount,
        public ?Offer $applied,
        public array $offers,
    ) {}

    /**
     * Display-only struck price, savings and floored discount percent, in integer paise.
     * compare_at is the existing comparison price when it is above the final price, else null.
     *
     * @return array{compare_at: ?string, savings: ?string, discount_percent: ?int}
     */
    public function displayPayload(?string $comparisonPrice): array
    {
        $compareAt = null;
        if ($this->final !== null && $comparisonPrice !== null) {
            $compare = OfferMath::toCents($comparisonPrice);
            if ($compare > OfferMath::toCents($this->final)) {
                $compareAt = $compare;
            }
        }

        $final = $this->final === null ? null : OfferMath::toCents($this->final);

        // With a struck price, savings and percent are measured against it, offer or not.
        if ($compareAt !== null) {
            return [
                'compare_at' => OfferMath::fromCents($compareAt),
                'savings' => OfferMath::fromCents($compareAt - $final),
                'discount_percent' => intdiv(($compareAt - $final) * 100, $compareAt),
            ];
        }

        // No struck price but an offer applies: measure against the base selling price.
        if ($this->applied !== null && $this->base !== null && $final !== null) {
            $base = OfferMath::toCents($this->base);
            $saved = $base - $final;
            if ($saved > 0 && $base > 0) {
                return [
                    'compare_at' => null,
                    'savings' => OfferMath::fromCents($saved),
                    'discount_percent' => intdiv($saved * 100, $base),
                ];
            }
        }

        return ['compare_at' => null, 'savings' => null, 'discount_percent' => null];
    }

    /** @return list<array<string, mixed>> */
    public function offersPayload(): array
    {
        return array_map(fn (Offer $o): array => [
            'id' => $o->id,
            'name' => $o->name,
            'type' => $o->type->value,
            'discount_type' => $o->discount_type->value,
            'discount_value' => (string) $o->discount_value,
            'badge_text' => $o->badge_text,
            'image_url' => $o->image_url,
            'terms' => $o->terms,
            'ends_at' => $o->ends_at?->toIso8601String(),
            'applied' => $this->applied?->id === $o->id,
        ], $this->offers);
    }
}
