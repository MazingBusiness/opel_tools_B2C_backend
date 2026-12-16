<?php

namespace App\Modules\Offer\Services;

use App\Modules\Cart\Models\CartItem;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Support\OfferMath;
use App\Modules\Offer\Support\OfferScope;
use App\Modules\Order\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Cart and order pricing. Listings and PDP use PriceService (non-conditional offers
 * only); here conditional offers (min quantity, new customer) are checked too.
 *
 * Per line at most ONE offer applies: the best eligible one (priority, then discount
 * after the B2B floor, then oldest). A conditional offer whose condition is not met is
 * skipped, so the line falls back to the next-best offer that is eligible.
 * One discount per line, so a later coupon can replace the offer on a line, never stack.
 */
class CartPricingService
{
    public function __construct(private readonly PriceService $prices) {}

    /**
     * Prices the shopper's cart once per request and keeps it on the request, so the
     * cart resources and the meta read the same breakdown.
     *
     * @param  Collection<int, CartItem>  $items
     * @return array{lines: array<int, array<string, mixed>>, subtotal: string, hints: list<array<string, mixed>>}
     */
    public function forRequest(Request $request, Collection $items): array
    {
        // Always price the shopper's whole cart: min-quantity counts eligible units across lines,
        // and resources may resolve before the controller has priced it.
        $pricing = $request->attributes->get('cart_pricing');
        if ($pricing === null) {
            $userId = $request->user()?->id;
            $all = $userId === null ? $items : CartItem::query()->where('user_id', $userId)->with(['product', 'variant'])->get();
            $pricing = $this->price($all, $userId);
        }
        $request->attributes->set('cart_pricing', $pricing);

        return $pricing;
    }

    /**
     * @param  Collection<int, CartItem>  $items
     * @return array{lines: array<int, array<string, mixed>>, subtotal: string, hints: list<array<string, mixed>>}
     *                                                                                                             lines keyed by cart item id; unavailable or out-of-stock lines are left out
     */
    public function price(Collection $items, ?int $userId): array
    {
        $lines = [];
        foreach ($items as $item) {
            $product = $item->product;
            $variant = $item->variant;
            if (! $product || ! $variant || ! $product->published || ! $product->approved) {
                continue;
            }
            $qty = min((int) $item->qty, max(0, $variant->effectiveStock()));
            if ($qty <= 0) {
                continue;
            }
            $candidates = $this->prices->cartCandidates($variant, $product);
            $lines[(int) $item->id] = [
                'item' => $item,
                'product' => $product,
                'qty' => $qty,
                'base' => $candidates['base'],
                'b2b' => $candidates['b2b'],
                'candidates' => $candidates['offers'],
            ];
        }

        $children = null;
        $scopes = [];
        $newCustomer = null;
        $eligibleUnits = [];
        $out = [];
        $hints = [];
        $subtotalCents = 0;

        foreach ($lines as $id => $line) {
            $applied = null;
            $discount = 0;
            $unmet = [];

            foreach ($line['candidates'] as $c) {
                /** @var Offer $offer */
                $offer = $c['offer'];
                if (! $offer->hasCartConditions()) {
                    [$applied, $discount] = [$offer, $c['discount']];
                    break;
                }

                $met = true;
                if ($offer->new_customers_only) {
                    $newCustomer ??= $this->isNewCustomer($userId);
                    $met = $newCustomer;
                }
                if ($met && $offer->min_quantity !== null) {
                    if (! isset($eligibleUnits[$offer->id])) {
                        $children ??= OfferScope::childrenMap();
                        $scopes[$offer->id] ??= OfferScope::fromOffer($offer, $children);
                        $eligibleUnits[$offer->id] = array_sum(array_map(
                            fn (array $l): int => $scopes[$offer->id]->matches($l['product']) ? $l['qty'] : 0,
                            $lines,
                        ));
                    }
                    $short = $offer->min_quantity - $eligibleUnits[$offer->id];
                    if ($short > 0) {
                        $met = false;
                        $unmet[] = ['offer' => $offer, 'add' => $short];
                    }
                } elseif (! $met) {
                    $unmet[] = ['offer' => $offer, 'add' => null];
                }

                if ($met) {
                    [$applied, $discount] = [$offer, $c['discount']];
                    break;
                }
            }

            $baseCents = $line['base'] === null ? null : OfferMath::toCents($line['base']);
            $finalCents = $baseCents === null ? null : $baseCents - $discount;
            $base = $baseCents === null ? null : OfferMath::fromCents($baseCents);
            $final = $finalCents === null ? null : OfferMath::fromCents($finalCents);

            // Clamped: the B2B floor cut this offer's discount below what the Rs 1 floor alone would give.
            $clamped = false;
            if ($applied !== null && ! $applied->allow_below_b2b && $baseCents !== null) {
                $clamped = $applied->discountCents($baseCents) > $discount;
            }

            $quote = new PriceQuote($base, $final, OfferMath::fromCents($discount), $applied, $applied === null ? [] : [$applied]);
            $qty = $line['qty'];
            $lineCents = ($finalCents ?? 0) * $qty;
            $subtotalCents += $lineCents;

            $out[$id] = [
                'qty' => $qty,
                'base_price' => $base,
                'unit_price' => $final,
                'line_total' => OfferMath::fromCents($lineCents),
                'offer_discount' => OfferMath::fromCents($discount),
                'offer' => $applied === null ? null : [
                    'id' => (int) $applied->id,
                    'name' => (string) $applied->name,
                    'source' => 'offer',
                    'conditional' => $applied->hasCartConditions(),
                ],
                // true when the applied offer is conditional (its conditions were met); null when it has none.
                'condition_met' => $applied !== null && $applied->hasCartConditions() ? true : null,
                'floor_applied' => $clamped,
                ...$quote->displayPayload($line['item']->variant->comparisonPrice()),
                'unmet_conditions' => array_map(fn (array $u): array => [
                    'offer_id' => (int) $u['offer']->id,
                    'offer_name' => (string) $u['offer']->name,
                    'add_quantity' => $u['add'],
                ], array_filter($unmet, fn (array $u): bool => $applied === null || $u['offer']->id !== $applied->id)),
            ];

            foreach ($unmet as $u) {
                if ($u['add'] !== null && $u['add'] > 0 && ($applied === null || $u['offer']->priority >= $applied->priority)) {
                    $hints[$u['offer']->id] = [
                        'offer_id' => (int) $u['offer']->id,
                        'offer_name' => (string) $u['offer']->name,
                        'add_quantity' => $u['add'],
                        'message' => "Add {$u['add']} more to get {$u['offer']->name}",
                    ];
                }
            }
        }

        return ['lines' => $out, 'subtotal' => OfferMath::fromCents($subtotalCents), 'hints' => array_values($hints)];
    }

    /**
     * Logged in, with no prior order other than cancelled, failed, or pending_payment
     * (an online payment never completed). COD orders start as processing, so they count.
     * Guests do not qualify until they log in.
     */
    public function isNewCustomer(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        return ! Order::query()
            ->where('user_id', $userId)
            ->whereNotIn('status', ['cancelled', 'failed', 'pending_payment'])
            ->exists();
    }
}
