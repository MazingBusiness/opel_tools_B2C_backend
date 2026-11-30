<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Shipping\Support\Serviceability;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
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
     * Delhivery's invoice-charges quote. Returns the first row (total_amount includes GST)
     * or null when Delhivery is unconfigured, unreachable or answers without a price.
     *
     * @param  'surface'|'express'  $mode
     * @param  'prepaid'|'cod'  $paymentType
     * @return array<string, mixed>|null
     */
    public function shippingCharges(string $mode, string $originPincode, string $destinationPincode, int $grams, string $paymentType, float $codAmount): ?array
    {
        $token = (string) config('services.delhivery.token');
        $base = rtrim((string) config('services.delhivery.base_url'), '/');
        if ($token === '' || $base === '') {
            Log::error('Delhivery not configured: DELHIVERY_API_TOKEN or DELHIVERY_BASE_URL is empty');

            return null;
        }

        $query = [
            'md' => $mode === 'express' ? 'E' : 'S',
            'ss' => 'Delivered',
            'o_pin' => $originPincode,
            'd_pin' => $destinationPincode,
            'cgm' => $grams,
            'pt' => $paymentType === 'cod' ? 'COD' : 'Pre-paid',
        ];
        if ($paymentType === 'cod') {
            $query['cod'] = round($codAmount, 2);
        }

        try {
            $response = Http::withHeaders(['Authorization' => 'Token '.$token])
                ->acceptJson()
                ->timeout((int) config('services.delhivery.timeout', 5))
                ->get($base.'/api/kinko/v1/invoice/charges/.json', $query);
        } catch (ConnectionException) {
            Log::warning('Delhivery shipping quote unreachable', ['destination' => $destinationPincode]);

            return null;
        }

        $row = $response->successful() ? $response->json('0') : null;
        if (! is_array($row) || ! is_numeric($row['total_amount'] ?? null)) {
            $status = $response->status();
            $level = in_array($status, [401, 403], true) ? 'error' : 'warning';
            Log::log($level, 'Delhivery shipping quote failed', ['destination' => $destinationPincode, 'status' => $status]);

            return null;
        }

        return $row;
    }

    /**
     * Books one forward shipment (CMU create). Outcome:
     *   created  — Delhivery returned a waybill;
     *   rejected — Delhivery answered and did not book it (safe to retry after fixing);
     *   unknown  — timeout, 5xx, unreadable body or a duplicate-reference reply: it may exist, look it up.
     * Request and response carry customer data, so only the reference and HTTP status are logged.
     *
     * @param  array<string, mixed>  $shipment
     * @return array{outcome: 'created'|'rejected'|'unknown', waybill: ?string, error: ?string}
     */
    public function createShipment(array $shipment, string $pickupLocation): array
    {
        $ref = (string) ($shipment['order'] ?? '');
        $response = $this->send('post', '/api/cmu/create.json', [
            'format' => 'json',
            'data' => json_encode(['shipments' => [$shipment], 'pickup_location' => ['name' => $pickupLocation]], JSON_UNESCAPED_UNICODE),
        ], asForm: true, timeout: 20);
        if ($response === null) {
            Log::warning('Delhivery create shipment unreachable', ['reference' => $ref]);

            return ['outcome' => 'unknown', 'waybill' => null, 'error' => 'Delhivery did not answer in time.'];
        }

        $status = $response->status();
        $body = $response->json();
        if ($status >= 500 || ! is_array($body)) {
            Log::warning('Delhivery create shipment failed', ['reference' => $ref, 'status' => $status]);

            return ['outcome' => $status >= 400 && $status < 500 ? 'rejected' : 'unknown', 'waybill' => null,
                'error' => "Delhivery answered HTTP {$status}."];
        }

        $package = is_array($body['packages'][0] ?? null) ? $body['packages'][0] : [];
        $waybill = trim((string) ($package['waybill'] ?? ''));
        if ($response->successful() && ($body['success'] ?? false) === true && $waybill !== '' && strcasecmp((string) ($package['status'] ?? ''), 'Success') === 0) {
            Log::info('Delhivery shipment created', ['reference' => $ref, 'waybill' => $waybill]);

            return ['outcome' => 'created', 'waybill' => $waybill, 'error' => null];
        }

        $remarks = array_filter(array_map('strval', array_merge((array) ($package['remarks'] ?? []), [(string) ($body['rmk'] ?? '')])));
        $error = substr(implode(' ', $remarks) ?: "Delhivery did not book the shipment (HTTP {$status}).", 0, 250);
        $level = in_array($status, [401, 403], true) ? 'error' : 'warning';
        Log::log($level, 'Delhivery create shipment rejected', ['reference' => $ref, 'status' => $status]);

        // A duplicate reference means an earlier attempt did book it.
        $outcome = stripos($error, 'duplicate') !== false ? 'unknown' : 'rejected';

        return ['outcome' => $outcome, 'waybill' => null, 'error' => $error];
    }

    /**
     * Looks a shipment up by our reference.
     *
     * @return array{found: ?bool, waybill: ?string, cancelled: bool} found=null when Delhivery could not answer
     */
    public function findByReference(string $reference): array
    {
        $response = $this->send('get', '/api/v1/packages/json/', ['ref_ids' => $reference]);
        if ($response === null || ! $response->successful() || ! is_array($response->json())) {
            Log::warning('Delhivery shipment lookup failed', ['reference' => $reference, 'status' => $response?->status()]);

            return ['found' => null, 'waybill' => null, 'cancelled' => false];
        }

        $shipment = $response->json('ShipmentData.0.Shipment');
        $waybill = is_array($shipment) ? trim((string) ($shipment['AWB'] ?? '')) : '';
        if ($waybill === '') {
            // Live miss (Nov 2026): HTTP 200 {"Error": "No such waybill or Order Id found"}.
            // Any other reply without a shipment is not proof that it was never booked.
            if (stripos((string) $response->json('Error'), 'no such') !== false) {
                return ['found' => false, 'waybill' => null, 'cancelled' => false];
            }
            Log::warning('Delhivery shipment lookup unclear', ['reference' => $reference, 'status' => $response->status()]);

            return ['found' => null, 'waybill' => null, 'cancelled' => false];
        }
        $status = strtolower((string) data_get($shipment, 'Status.Status', ''));

        return ['found' => true, 'waybill' => $waybill, 'cancelled' => str_contains($status, 'cancel')];
    }

    /** @return array{ok: bool, error: ?string} */
    public function cancelShipment(string $waybill): array
    {
        $response = $this->send('post', '/api/p/edit', ['waybill' => $waybill, 'cancellation' => 'true']);
        if ($response !== null && $response->successful() && $response->json('status') === true) {
            Log::info('Delhivery shipment cancelled', ['waybill' => $waybill]);

            return ['ok' => true, 'error' => null];
        }
        Log::warning('Delhivery cancel failed', ['waybill' => $waybill, 'status' => $response?->status()]);
        $remark = $response?->json('remark') ?? $response?->json('error');

        return ['ok' => false, 'error' => is_string($remark) && $remark !== '' ? substr($remark, 0, 250) : 'Delhivery did not confirm the cancellation.'];
    }

    /** Short-lived PDF link for the packing slip (shipping label), or null. */
    public function packingSlipUrl(string $waybill): ?string
    {
        $response = $this->send('get', '/api/p/packing_slip', ['wbns' => $waybill, 'pdf' => 'true']);
        $url = $response?->successful() ? $response->json('packages.0.pdf_download_link') : null;
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            Log::warning('Delhivery label fetch failed', ['waybill' => $waybill, 'status' => $response?->status()]);

            return null;
        }

        return $url;
    }

    /** @return array{ok: bool, pickup_id: ?string, error: ?string} */
    public function requestPickup(string $pickupLocation, string $date, string $time, int $packages): array
    {
        $response = $this->send('post', '/fm/request/new/', [
            'pickup_location' => $pickupLocation,
            'pickup_date' => $date,
            'pickup_time' => $time,
            'expected_package_count' => $packages,
        ]);
        $id = $response?->successful() ? $response->json('pickup_id') : null;
        if (is_scalar($id) && (string) $id !== '') {
            return ['ok' => true, 'pickup_id' => (string) $id, 'error' => null];
        }
        Log::warning('Delhivery pickup request failed', ['pickup_date' => $date, 'status' => $response?->status()]);
        $err = $response?->json('error.message') ?? $response?->json('error') ?? $response?->json('prepaid');

        return ['ok' => false, 'pickup_id' => null, 'error' => is_string($err) && $err !== '' ? substr($err, 0, 250) : 'Delhivery did not confirm the pickup.'];
    }

    /**
     * Track up to 50 waybills. Per-AWB parse errors are returned in `shipments[awb].error`
     * so one bad packet cannot drop the rest of the batch.
     * Dates and times are left raw here; the tracking service parses them as Asia/Kolkata.
     *
     * @param  list<string>  $waybills
     * @return array{ok: bool, status: ?int, shipments: array<string, array<string, mixed>>, error: ?string}
     */
    public function trackByWaybills(array $waybills): array
    {
        $waybills = array_values(array_unique(array_filter(array_map('strval', $waybills))));
        if ($waybills === []) {
            return ['ok' => true, 'status' => null, 'shipments' => [], 'error' => null];
        }
        if (count($waybills) > 50) {
            throw new \InvalidArgumentException('Delhivery tracking accepts at most 50 waybills per call.');
        }

        $response = $this->send('get', '/api/v1/packages/json/', ['waybill' => implode(',', $waybills)], timeout: 10);
        if ($response === null) {
            Log::warning('Delhivery tracking unreachable', ['waybill_count' => count($waybills)]);

            return ['ok' => false, 'status' => null, 'shipments' => [], 'error' => 'Delhivery did not answer in time.'];
        }

        $status = $response->status();
        if (in_array($status, [401, 403], true)) {
            Log::error('Delhivery tracking unauthorised', ['status' => $status, 'waybill_count' => count($waybills)]);

            return ['ok' => false, 'status' => $status, 'shipments' => [], 'error' => 'Delhivery refused the tracking request.'];
        }
        if (! $response->successful() || ! is_array($response->json())) {
            Log::warning('Delhivery tracking failed', ['status' => $status, 'waybill_count' => count($waybills)]);

            return ['ok' => false, 'status' => $status, 'shipments' => [], 'error' => 'Delhivery did not return tracking data.'];
        }

        $parsed = [];
        $rows = $response->json('ShipmentData');
        if (is_array($rows)) {
            foreach ($rows as $i => $row) {
                try {
                    $packet = self::parseTrackingRow($row);
                    if ($packet['awb'] === '') {
                        continue;
                    }
                    $parsed[$packet['awb']] = $packet;
                } catch (\Throwable $e) {
                    Log::warning('Delhivery tracking packet skipped', ['index' => $i, 'error' => $e->getMessage()]);
                }
            }
        }

        foreach ($waybills as $awb) {
            if (! isset($parsed[$awb])) {
                $topError = self::text($response->json('Error'));
                $parsed[$awb] = [
                    'awb' => $awb,
                    'found' => false,
                    'error' => $topError ?? 'No tracking data for this waybill.',
                    'status_type' => null,
                    'status' => null,
                    'status_at' => null,
                    'location' => null,
                    'instructions' => null,
                    'expected_delivery_date' => null,
                    'scans' => [],
                ];
            }
        }

        return ['ok' => true, 'status' => $status, 'shipments' => $parsed, 'error' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseTrackingRow(mixed $row): array
    {
        $shipment = is_array($row) ? ($row['Shipment'] ?? $row) : null;
        if (! is_array($shipment)) {
            throw new \RuntimeException('Missing Shipment object.');
        }
        $awb = trim((string) ($shipment['AWB'] ?? ''));
        $status = is_array($shipment['Status'] ?? null) ? $shipment['Status'] : [];
        $scans = [];
        $rawScans = $shipment['Scans'] ?? [];
        if (is_array($rawScans)) {
            foreach ($rawScans as $scanRow) {
                $detail = is_array($scanRow) ? ($scanRow['ScanDetail'] ?? $scanRow) : null;
                if (! is_array($detail)) {
                    continue;
                }
                $scans[] = [
                    'scan' => (string) ($detail['Scan'] ?? $detail['Status'] ?? ''),
                    'scan_type' => (string) ($detail['ScanType'] ?? $detail['Type'] ?? ''),
                    'scan_datetime' => (string) ($detail['ScanDateTime'] ?? $detail['StatusDateTime'] ?? ''),
                    'location' => (string) ($detail['ScannedLocation'] ?? $detail['StatusLocation'] ?? $detail['Location'] ?? ''),
                    'instructions' => (string) ($detail['Instructions'] ?? ''),
                ];
            }
        }

        return [
            'awb' => $awb,
            'found' => $awb !== '',
            'error' => null,
            'status_type' => self::text($status['StatusType'] ?? null),
            'status' => self::text($status['Status'] ?? null),
            'status_at' => self::text($status['StatusDateTime'] ?? null),
            'location' => self::text($status['StatusLocation'] ?? null),
            'instructions' => self::text($status['Instructions'] ?? null),
            'expected_delivery_date' => self::text($shipment['ExpectedDeliveryDate'] ?? $shipment['PromisedDeliveryDate'] ?? null),
            'scans' => $scans,
        ];
    }

    /** Null when Delhivery is unconfigured or unreachable. Never logs the token or the payload. */
    private function send(string $method, string $path, array $payload, bool $asForm = false, ?int $timeout = null): ?Response
    {
        $token = (string) config('services.delhivery.token');
        $base = rtrim((string) config('services.delhivery.base_url'), '/');
        if ($token === '' || $base === '') {
            Log::error('Delhivery not configured: DELHIVERY_API_TOKEN or DELHIVERY_BASE_URL is empty');

            return null;
        }

        $request = Http::withHeaders(['Authorization' => 'Token '.$token])
            ->acceptJson()
            ->timeout($timeout ?? (int) config('services.delhivery.timeout', 5));
        if ($asForm) {
            $request = $request->asForm();
        }

        try {
            return $method === 'get' ? $request->get($base.$path, $payload) : $request->post($base.$path, $payload);
        } catch (ConnectionException) {
            return null;
        }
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
