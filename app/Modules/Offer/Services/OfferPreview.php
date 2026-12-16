<?php

namespace App\Modules\Offer\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Support\OfferMath;
use App\Modules\Offer\Support\OfferScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an offer (saved or not) would do: how many products it reaches, a
 * sample of prices, and warnings. Uses the same OfferScope as pricing.
 */
class OfferPreview
{
    public const SAMPLE = 8;

    public function __construct(private readonly PriceService $prices) {}

    /** @return array{products: int, in_stock: int, sample: list<array<string, mixed>>, warnings: list<array<string, mixed>>} */
    public function for(Offer $offer): array
    {
        $scope = OfferScope::fromOffer($offer, OfferScope::childrenMap());
        $reached = fn (): Builder => Product::query()->published()->whereRaw($scope->toSql('products'));

        $products = $reached()->count();
        $inStock = $products === 0 ? 0 : $reached()
            ->whereHas('variants', fn (Builder $v) => $v->whereRaw(ProductVariant::effectiveStockSql().' > 0'))
            ->count();

        $sample = $reached()->with('defaultVariant')->orderByDesc('products.id')->limit(self::SAMPLE)->get()
            ->map(function (Product $p) use ($offer): ?array {
                $variant = $p->defaultVariant;
                $base = $variant?->baseUnitPrice();
                if ($variant === null || $base === null) {
                    return null;
                }
                $baseCents = OfferMath::toCents($base);
                $b2bCents = PriceService::b2bCents($variant);
                $offerCents = $baseCents - $offer->discountCents($baseCents, $b2bCents);

                return [
                    'id' => (int) $p->id,
                    'name' => (string) $p->name,
                    'part_no' => $variant->part_no,
                    'base_price' => OfferMath::fromCents($baseCents),
                    'current_price' => $variant->priceQuote($p)->final,
                    'offer_price' => OfferMath::fromCents($offerCents),
                    'b2b_price' => $b2bCents === null ? null : OfferMath::fromCents($b2bCents),
                    // The B2B floor cut the discount (only when the offer may not go below B2B).
                    'clamped' => ! $offer->allow_below_b2b && $offerCents > $baseCents - $offer->discountCents($baseCents),
                    // Real discount off the base price after the floor, floored to a whole percent.
                    'effective_percent' => $baseCents > 0 ? intdiv(($baseCents - $offerCents) * 100, $baseCents) : 0,
                ];
            })
            ->filter()
            ->values()
            ->all();

        return [
            'products' => $products,
            'in_stock' => $inStock,
            'sample' => $sample,
            'warnings' => $this->warnings($offer, $reached, $products, $inStock, $sample),
        ];
    }

    /**
     * @param  callable(): Builder<Product>  $reached
     * @param  list<array<string, mixed>>  $sample
     * @return list<array<string, mixed>>
     */
    private function warnings(Offer $offer, callable $reached, int $products, int $inStock, array $sample): array
    {
        $warnings = [];
        if ($products === 0) {
            $warnings[] = ['code' => 'no_products', 'message' => 'This offer does not reach any published product.'];
        } elseif ($inStock === 0) {
            $warnings[] = ['code' => 'no_stock', 'message' => 'None of the products this offer reaches are in stock.'];
        }

        $noEffect = count(array_filter($sample, fn (array $s): bool => $s['offer_price'] === $s['base_price']));
        if ($noEffect > 0) {
            $warnings[] = ['code' => 'no_effect', 'message' => "The offer does not lower the price of {$noEffect} of the sampled products."];
        }

        foreach ($sample as $row) {
            if ($row['clamped']) {
                $warnings[] = [
                    'code' => 'b2b_floor',
                    'product_id' => $row['id'],
                    'message' => "{$row['name']}: Capped at B2B price — actual discount {$row['effective_percent']}%",
                ];
            }
        }
        if ($offer->hasCartConditions()) {
            $warnings[] = ['code' => 'cart_conditions', 'message' => 'This offer has conditions, so it applies in the cart only. Listings and product pages show the normal price.'];
        }

        if ($products === 0) {
            return $warnings;
        }

        foreach ($this->prices->liveScopes() as $id => $other) {
            if ($id === $offer->id) {
                continue;
            }
            $overlap = $reached()->whereRaw($other->toSql('products'))->count();
            if ($overlap === 0) {
                continue;
            }
            $live = Offer::query()->find($id, ['id', 'name', 'priority']);
            $warnings[] = [
                'code' => 'overlap',
                'offer_id' => $id,
                'products' => $overlap,
                'message' => "Overlaps live offer \"{$live?->name}\" (priority {$live?->priority}) on {$overlap} products. "
                    .'The higher priority wins; on a tie, the lower price wins.',
            ];
        }

        return $warnings;
    }
}
