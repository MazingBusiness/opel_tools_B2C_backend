<?php

namespace App\Modules\Offer\Support;

/** The full offer catalogue. Only PRODUCT_LEVEL_ACTIVE types change prices today. */
enum OfferType: string
{
    case ProductDiscount = 'product_discount';
    case CategoryBrandSale = 'category_brand_sale';
    case DealOfTheDay = 'deal_of_the_day';
    case Coupon = 'coupon';
    case Combo = 'combo';
    case BuyXGetY = 'buy_x_get_y';
    case Bulk = 'bulk';
    case CartValue = 'cart_value';
    case Campaign = 'campaign';
    case PaymentOffer = 'payment_offer';
    case Clearance = 'clearance';

    /** Types the Price Service applies to product prices. */
    public const PRODUCT_LEVEL_ACTIVE = [self::ProductDiscount, self::CategoryBrandSale];

    /** @return list<string> */
    public static function productLevelActiveValues(): array
    {
        return array_map(fn (self $t): string => $t->value, self::PRODUCT_LEVEL_ACTIVE);
    }
}
