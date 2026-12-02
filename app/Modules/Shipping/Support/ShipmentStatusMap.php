<?php

namespace App\Modules\Shipping\Support;

/**
 * Maps a Delhivery (StatusType, Status) pair onto our tracking_status.
 * "RTO" as a whole word in either field always wins — Delhivery can send StatusType DL with Status "RTO".
 * Delivered is StatusType DL only; wording like "Not Delivered" is not a delivery.
 */
final class ShipmentStatusMap
{
    public const BOOKED = 'booked';

    public const PICKED_UP = 'picked_up';

    public const IN_TRANSIT = 'in_transit';

    public const OUT_FOR_DELIVERY = 'out_for_delivery';

    public const DELIVERED = 'delivered';

    public const RTO = 'rto';

    public const UNDELIVERED = 'undelivered';

    public const CANCELLED = 'cancelled';

    public static function map(?string $statusType, ?string $status): string
    {
        $type = strtoupper(trim((string) $statusType));
        $text = trim((string) $status);
        $hay = strtolower($type.' '.$text);

        if (preg_match('/\brto\b/', $hay) || $type === 'RT') {
            return self::RTO;
        }
        if ($type === 'CN' || str_contains($hay, 'cancel')) {
            return self::CANCELLED;
        }
        if ($type === 'DL') {
            return self::DELIVERED;
        }
        if (str_contains($hay, 'out for delivery') || preg_match('/\bdispatched\b/', $hay) || preg_match('/\bofd\b/', $hay)) {
            return self::OUT_FOR_DELIVERY;
        }
        if (str_contains($hay, 'undelivered') || str_contains($hay, 'not delivered')
            || str_contains($hay, 'failed delivery') || str_contains($hay, 'delivery failed')) {
            return self::UNDELIVERED;
        }
        // Manifested / not-picked often arrive with StatusType UD; don't treat those as picked up or in transit.
        if (preg_match('/manifest|not picked|pending|scheduled|uploaded|pre-alert/', $hay)) {
            return self::BOOKED;
        }
        if (str_contains($hay, 'in transit')) {
            return self::IN_TRANSIT;
        }
        if ($type === 'PU' || preg_match('/\bpicked\b/', $hay)) {
            return self::PICKED_UP;
        }
        if ($type === 'UD') {
            return self::IN_TRANSIT;
        }

        return self::BOOKED;
    }

    /**
     * Apply a newly mapped status onto the stored one without regressing.
     * Never write booked once past it; never regress back to picked_up once in transit/OFD/undelivered;
     * never leave delivered or rto; in_transit / out_for_delivery / undelivered may move among themselves.
     */
    public static function advance(?string $current, string $mapped): string
    {
        $current = $current ?: self::BOOKED;

        if (in_array($current, [self::DELIVERED, self::RTO], true)) {
            return $current;
        }
        if ($mapped === self::CANCELLED) {
            return self::CANCELLED;
        }
        if ($mapped === self::BOOKED) {
            return $current;
        }
        if ($mapped === self::PICKED_UP && in_array($current, [self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::UNDELIVERED], true)) {
            return $current;
        }
        if (in_array($mapped, [self::DELIVERED, self::RTO, self::PICKED_UP, self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::UNDELIVERED], true)) {
            return $mapped;
        }

        return $current;
    }
}
