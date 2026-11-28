<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Shipping\Support\Serviceability;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Delhivery B2C client. The token never leaves the backend and is never logged.
 */
class DelhiveryClient
{
    public function pincode(string $pincode): Serviceability
    {
        $token = (string) config('services.delhivery.token');
        $base = rtrim((string) config('services.delhivery.base_url'), '/');
        if ($token === '' || $base === '') {
            // Blocks every online payment while COD still works: make it loud.
            Log::error('Delhivery not configured: DELHIVERY_API_TOKEN or DELHIVERY_BASE_URL is empty');

            return Serviceability::unknown($pincode);
        }

        try {
            $response = Http::withHeaders(['Authorization' => 'Token '.$token])
                ->acceptJson()
                ->timeout((int) config('services.delhivery.timeout', 5))
                ->get($base.'/c/api/pin-codes/json/', ['filter_codes' => $pincode]);
        } catch (ConnectionException) {
            Log::warning('Delhivery pincode check unreachable', ['pincode' => $pincode]);

            return Serviceability::unknown($pincode);
        }

        $codes = $response->successful() ? $response->json('delivery_codes') : null;
        if (! is_array($codes)) {
            $status = $response->status();
            $level = in_array($status, [401, 403], true) ? 'error' : 'warning';
            Log::log($level, 'Delhivery pincode check failed', ['pincode' => $pincode, 'status' => $status]);

            return Serviceability::unknown($pincode);
        }

        return self::parse($pincode, $codes);
    }

    /**
     * Field meanings checked against a live response (Nov 2026): flags are "Y"/"N";
     * an unserved pincode returns an empty list. COD needs both `cod` and `cash`
     * (e.g. 194103 Kargil returns cod=Y, cash=N). A remark mentioning embargo is a
     * temporary stop.
     *
     * @param  array<int, mixed>  $codes
     */
    public static function parse(string $pincode, array $codes): Serviceability
    {
        $row = null;
        foreach ($codes as $code) {
            $candidate = is_array($code) ? ($code['postal_code'] ?? null) : null;
            if (is_array($candidate) && (string) ($candidate['pin'] ?? '') === $pincode) {
                $row = $candidate;
                break;
            }
        }
        if ($row === null) {
            return Serviceability::notServiceable($pincode);
        }

        $yes = fn (string $key): bool => strtoupper(trim((string) ($row[$key] ?? ''))) === 'Y';
        $embargoed = str_contains(strtolower((string) ($row['remarks'] ?? '')), 'embargo');
        $prepaid = $yes('pre_paid') && ! $embargoed;
        $cod = $yes('cod') && $yes('cash') && ! $embargoed;

        return new Serviceability(
            $pincode,
            ($prepaid || $cod) ? Serviceability::SERVICEABLE : Serviceability::NOT_SERVICEABLE,
            $prepaid,
            $cod,
            $yes('is_oda'),
            self::text($row['city'] ?? null),
            self::text($row['district'] ?? null),
            self::text($row['state_code'] ?? null),
        );
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
