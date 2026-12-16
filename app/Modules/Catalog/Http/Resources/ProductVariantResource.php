<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Offer\Services\CartPricingService;
use App\Modules\Offer\Services\ConditionalOfferList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductVariant
 */
class ProductVariantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $thumbnail = $this->thumbnail_img ?: $this->product?->thumbnail_img;
        $quote = $this->priceQuote($this->product);

        return [
            'id' => $this->id,
            'part_no' => $this->part_no,
            'label' => $this->label,
            'options' => empty($this->options) ? (object) [] : $this->options,
            'unit_price' => $this->unit_price,
            'list_price' => $this->list_price,
            'mrp' => $this->mrp,
            'comparison_price' => $this->comparisonPrice(),
            'best_price' => $quote->final,
            'offer_discount' => $quote->discount,
            'offers' => $quote->offersPayload(),
            ...$quote->displayPayload($this->comparisonPrice()),
            'conditional_offers' => app(ConditionalOfferList::class)->for($this->resource, $this->product, self::viewerIsNewCustomer($request)),
            'carton_price' => $this->carton_price,
            'current_stock' => $this->current_stock,
            'in_stock' => $this->inStock(),
            'min_qty' => $this->min_qty,
            'hsncode' => $this->hsncode ?: $this->product?->hsncode,
            'thumbnail_img' => $thumbnail,
            'is_default' => $this->is_default,
            'godown' => $this->whenLoaded('warehouses', function () {
                return $this->warehouses->map(fn ($warehouse): array => [
                    'warehouse_code' => $warehouse->warehouse_code,
                    'qty' => $warehouse->qty,
                ])->values()->all();
            }),
        ];
    }

    /**
     * Resolved once per request. The detail route has no auth middleware, so the
     * Sanctum guard is asked directly; it reads the Bearer token if one was sent.
     */
    private static function viewerIsNewCustomer(Request $request): bool
    {
        if (! $request->attributes->has('viewer_is_new_customer')) {
            $user = $request->user('sanctum');
            $request->attributes->set(
                'viewer_is_new_customer',
                $user !== null && ! $user->isDisabled() && app(CartPricingService::class)->isNewCustomer((int) $user->id),
            );
        }

        return (bool) $request->attributes->get('viewer_is_new_customer');
    }
}
