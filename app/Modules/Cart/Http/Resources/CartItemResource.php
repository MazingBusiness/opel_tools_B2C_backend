<?php

namespace App\Modules\Cart\Http\Resources;

use App\Modules\Catalog\Http\Resources\BrandResource;
use App\Modules\Offer\Services\CartPricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Live-joined catalog fields (not snapshotted at add-time).
 */
class CartItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->product;
        $variant = $this->variant;

        $available = $product !== null
            && (bool) $product->published
            && (bool) $product->approved
            && $variant !== null;

        // Effective values (admin overrides merged on the model).
        $quote = $available ? $variant->priceQuote($product) : null;
        // Cart breakdown (conditional offers, fallback); falls back to the listing quote if absent.
        $line = $available ? (app(CartPricingService::class)->forRequest($request, collect([$this->resource]))['lines'][(int) $this->id] ?? null) : null;
        $unitPrice = $line !== null ? (float) $line['unit_price'] : ($quote !== null ? (float) $quote->final : 0.0);
        $mrp = $available ? (float) ($variant->mrp ?? $variant->list_price ?? $variant->unit_price) : 0.0;
        $listPrice = $available ? (float) ($variant->list_price ?? $variant->unit_price) : 0.0;
        $stock = $available ? $variant->effectiveStock() : 0;
        $minQty = $available
            ? max(1, (int) ($variant->min_qty ?? $product->min_qty ?? 1))
            : 1;
        $qty = (int) $this->qty;
        $inStock = $available && $stock > 0;
        $qtyClamped = $available ? min($qty, max(0, $stock)) : 0;

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'variant_id' => $this->variant_id,
            'qty' => $qty,
            'added_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'available' => $available,
            'in_stock' => $inStock,
            'min_qty' => $minQty,
            'max_qty' => $available ? min(99, max(0, $stock)) : 0,
            'line_total' => $line !== null ? (float) $line['line_total'] : round($unitPrice * $qtyClamped, 2),
            'pricing' => $line,
            'product' => $available ? [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'thumbnail_img' => $variant->thumbnail_img ?: $product->thumbnail_img,
                'brand' => $product->relationLoaded('brand')
                    ? new BrandResource($product->brand)
                    : null,
            ] : null,
            'variant' => $available ? [
                'id' => $variant->id,
                'part_no' => $variant->part_no,
                'label' => $variant->label,
                'unit_price' => $variant->unit_price,
                'list_price' => $listPrice,
                'mrp' => $mrp,
                'comparison_price' => $variant->comparisonPrice(),
                'best_price' => $line !== null ? $line['unit_price'] : $quote?->final,
                'offer_discount' => $line !== null ? $line['offer_discount'] : $quote?->discount,
                'offers' => $line !== null
                    ? ($line['offer'] === null ? [] : [['id' => $line['offer']['id'], 'name' => $line['offer']['name'], 'applied' => true]])
                    : ($quote?->offersPayload() ?? []),
                ...($line !== null
                    ? ['compare_at' => $line['compare_at'], 'savings' => $line['savings'], 'discount_percent' => $line['discount_percent']]
                    : ($quote?->displayPayload($variant->comparisonPrice()) ?? ['compare_at' => null, 'savings' => null, 'discount_percent' => null])),
                'current_stock' => $stock,
                'min_qty' => $minQty,
            ] : null,
            // Hint for FE if stored qty exceeds live stock (does not auto-mutate).
            'qty_exceeds_stock' => $available && $qty > $stock,
            'effective_qty' => $qtyClamped,
        ];
    }
}
