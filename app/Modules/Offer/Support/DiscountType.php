<?php

namespace App\Modules\Offer\Support;

enum DiscountType: string
{
    case Percentage = 'percentage';
    case Flat = 'flat';
    case SpecialPrice = 'special_price';
}
