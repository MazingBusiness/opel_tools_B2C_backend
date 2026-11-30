<?php

namespace App\Modules\Shipping\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Throwable;

/** Delhivery timestamps are Indian Standard Time and usually have no zone suffix. */
final class DelhiveryTime
{
    public const TZ = 'Asia/Kolkata';

    private const FORMATS = [
        'Y-m-d H:i:s',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i:sP',
        'Y-m-d\TH:i:s.u',
        'd-m-Y H:i:s',
        'd/m/Y H:i:s',
        'Y-m-d H:i',
        'Y-m-d',
        'd-m-Y',
        'd/m/Y',
    ];

    public static function parse(?string $raw): ?CarbonInterface
    {
        $raw = trim((string) $raw);
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return null;
        }

        foreach (self::FORMATS as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $raw, self::TZ);
                if ($parsed instanceof Carbon) {
                    return $parsed;
                }
            } catch (Throwable) {
            }
        }

        try {
            return Carbon::parse($raw, self::TZ);
        } catch (Throwable) {
            return null;
        }
    }

    public static function date(?string $raw): ?string
    {
        $parsed = self::parse($raw);

        return $parsed?->timezone(self::TZ)->toDateString();
    }
}
