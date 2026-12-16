<?php

namespace App\Modules\Order\Support;

use RuntimeException;

/** Checkout subtotal no longer matches what the shopper was shown (e.g. an offer ended). */
final class PricesChanged extends RuntimeException
{
    public function __construct(public readonly float $subtotal)
    {
        parent::__construct('Prices changed.');
    }
}
