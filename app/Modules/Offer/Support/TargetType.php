<?php

namespace App\Modules\Offer\Support;

enum TargetType: string
{
    case Product = 'product';
    case Category = 'category';
    case Group = 'group';
    case Brand = 'brand';
}
