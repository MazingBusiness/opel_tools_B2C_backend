<?php

namespace App\Modules\Offer\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Support\CatalogCache;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Support\OfferMath;
use App\Modules\Offer\Support\OfferScope;
use App\Modules\Offer\Support\OfferState;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The one place product prices come from. Base price (B2B + markup, or admin
 * override) minus the best live product offer: highest priority, then the
 * lowest resulting price, then the oldest offer.
 *
 * OfferSql is the SQL twin used for filter / sort / facets; both match products
 * through the same OfferScope (category targets include subcategories).
 */
class PriceService
{
    private ?string $memoKey = null;

    /** @var Collection<int, Offer> */
    private Collection $liveOffers;

    /** @var array<int, OfferScope> */
    private array $scopes = [];

    private ?string $cartMemoKey = null;

    /** @var Collection<int, Offer> live offers that have cart conditions */
    private Collection $conditionalOffers;

    /** @var array<int, OfferScope> */
    private array $conditionalScopes = [];

    public function quote(ProductVariant $variant, ?Product $product = null): PriceQuote
    {
        $base = $variant->baseUnitPrice();
        $product ??= $variant->product;

        if ($base === null || $product === null) {
            return new PriceQuote($base, $base, '0.00', null, []);
        }

        $baseCents = OfferMath::toCents($base);
        $b2bCents = self::b2bCents($variant);
        $this->load();
        $scored = $this->liveOffers
            ->filter(fn (Offer $o): bool => $this->scopes[$o->id]->matches($product))
            ->map(fn (Offer $o): array => ['offer' => $o, 'discount' => $o->discountCents($baseCents, $b2bCents)])
            // An offer that would not lower the price does not apply.
            ->filter(fn (array $s): bool => $s['discount'] > 0)
            ->sort(fn (array $a, array $b): int => [$b['offer']->priority, $b['discount'], $a['offer']->id]
                <=> [$a['offer']->priority, $a['discount'], $b['offer']->id])
            ->values();

        $best = $scored->first();
        $discount = $best['discount'] ?? 0;

        return new PriceQuote(
            OfferMath::fromCents($baseCents),
            OfferMath::fromCents($baseCents - $discount),
            OfferMath::fromCents($discount),
            $best['offer'] ?? null,
            $scored->pluck('offer')->all(),
        );
    }

    /**
     * Every live offer matching the product, conditional ones included, best first
     * (priority, then discount after the B2B floor, then oldest). Cart pricing only;
     * conditions are checked by CartPricingService.
     *
     * @return array{base: ?string, b2b: ?int, offers: list<array{offer: Offer, discount: int}>}
     */
    public function cartCandidates(ProductVariant $variant, ?Product $product = null): array
    {
        $base = $variant->baseUnitPrice();
        $product ??= $variant->product;
        if ($base === null || $product === null) {
            return ['base' => $base, 'b2b' => null, 'offers' => []];
        }

        $baseCents = OfferMath::toCents($base);
        $b2bCents = self::b2bCents($variant);
        $this->load();
        $this->loadConditional();
        $scopes = $this->scopes + $this->conditionalScopes;

        $offers = $this->liveOffers->concat($this->conditionalOffers)
            ->filter(fn (Offer $o): bool => $scopes[$o->id]->matches($product))
            ->map(fn (Offer $o): array => ['offer' => $o, 'discount' => $o->discountCents($baseCents, $b2bCents)])
            ->filter(fn (array $s): bool => $s['discount'] > 0)
            ->sort(fn (array $a, array $b): int => [$b['offer']->priority, $b['discount'], $a['offer']->id]
                <=> [$a['offer']->priority, $a['discount'], $b['offer']->id])
            ->values()
            ->all();

        return ['base' => OfferMath::fromCents($baseCents), 'b2b' => $b2bCents, 'offers' => $offers];
    }

    /** Raw B2B unit price in paise (no admin override, no markup), or null. */
    public static function b2bCents(ProductVariant $variant): ?int
    {
        $b2b = $variant->b2bValue('unit_price');

        return $b2b === null ? null : OfferMath::toCents((string) $b2b);
    }

    private function loadConditional(): void
    {
        $key = CatalogCache::version().'@'.now()->getTimestamp();
        if ($this->cartMemoKey === $key) {
            return;
        }

        $this->conditionalOffers = Offer::query()->pricingProducts(now(), true)->with('targets')->get()
            ->filter(fn (Offer $o): bool => $o->hasCartConditions())
            ->values();
        $children = $this->conditionalOffers->isEmpty() ? [] : OfferScope::childrenMap();
        $this->conditionalScopes = $this->conditionalOffers
            ->mapWithKeys(fn (Offer $o): array => [$o->id => OfferScope::fromOffer($o, $children)])
            ->all();
        $this->cartMemoKey = $key;
    }

    /** @return array<int, OfferScope> live offers by id */
    public function liveScopes(): array
    {
        $this->load();

        return $this->scopes;
    }

    /**
     * Seconds until the next offer starts or ends (capped at $max), so cached
     * payloads with prices expire at the boundary. The boundary is cached under
     * the catalog version (offer saves bump it) and recomputed once it passes.
     */
    public function secondsUntilNextBoundary(int $max): int
    {
        $key = CatalogCache::key('offer-next-boundary');
        $now = now()->getTimestamp();
        $cached = Cache::get($key);

        if (! is_array($cached) || ($cached['at'] !== null && $cached['at'] <= $now)) {
            $cached = ['at' => $this->nextBoundaryTimestamp($now)];
            Cache::put($key, $cached, 86400);
        }

        return $cached['at'] === null ? $max : max(1, min($max, $cached['at'] - $now));
    }

    private function nextBoundaryTimestamp(int $now): ?int
    {
        return Offer::query()
            ->where('state', OfferState::Active->value)
            ->get(['starts_at', 'ends_at'])
            ->flatMap(fn (Offer $o): array => [$o->starts_at?->getTimestamp(), $o->ends_at?->getTimestamp()])
            ->filter(fn (?int $at): bool => $at !== null && $at > $now)
            ->min();
    }

    private function load(): void
    {
        // Memoized per second and catalog version (offer saves bump it).
        $key = CatalogCache::version().'@'.now()->getTimestamp();
        if ($this->memoKey === $key) {
            return;
        }

        $this->liveOffers = Offer::query()->pricingProducts(now())->with('targets')->get();
        $children = $this->liveOffers->isEmpty() ? [] : OfferScope::childrenMap();
        $this->scopes = $this->liveOffers
            ->mapWithKeys(fn (Offer $o): array => [$o->id => OfferScope::fromOffer($o, $children)])
            ->all();
        $this->memoKey = $key;
    }
}
