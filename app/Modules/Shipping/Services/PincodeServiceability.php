<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Shipping\Support\Serviceability;
use Illuminate\Support\Facades\Cache;

/**
 * Cached pincode check. Only real Delhivery answers are cached; `unknown` is
 * retried on the next call. Unserved pincodes expire sooner because Delhivery
 * adds coverage over time.
 */
class PincodeServiceability
{
    private const SERVICEABLE_TTL = 86400;

    private const NOT_SERVICEABLE_TTL = 21600;

    public function __construct(private readonly DelhiveryClient $delhivery) {}

    public function check(string $pincode): Serviceability
    {
        $key = 'delhivery:pincode:v1:'.$pincode;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return Serviceability::fromArray($cached);
        }

        $result = $this->delhivery->pincode($pincode);
        if (! $result->isUnknown()) {
            $ttl = $result->isServiceable() ? self::SERVICEABLE_TTL : self::NOT_SERVICEABLE_TTL;
            Cache::put($key, $result->toArray(), $ttl);
        }

        return $result;
    }
}
