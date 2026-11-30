<?php

namespace App\Modules\Shipping\Support;

use App\Modules\Shipping\Models\Shipment;

final class ShipmentPresenter
{
    public static function trackingUrl(string $waybill): string
    {
        return 'https://www.delhivery.com/track/package/'.$waybill;
    }

    /**
     * Public track DTO: no scan history, no facility-level instructions.
     *
     * @return array<string, mixed>
     */
    public static function public(Shipment $s): array
    {
        return [
            'waybill' => $s->waybill,
            'tracking_status' => $s->tracking_status,
            'expected_delivery_date' => $s->expected_delivery_date?->toDateString(),
            'location' => $s->last_location,
            'last_checked_at' => $s->last_polled_at?->toIso8601String(),
            'tracking_url' => $s->waybill ? self::trackingUrl($s->waybill) : null,
        ];
    }

    /**
     * Logged-in owner: public fields plus the scan timeline.
     *
     * @return array<string, mixed>
     */
    public static function owner(Shipment $s): array
    {
        return [
            ...self::public($s),
            'events' => self::events($s),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function admin(Shipment $s): array
    {
        return [
            'id' => $s->id,
            'invoice_id' => $s->invoice_id,
            'status' => $s->status,
            'tracking_status' => $s->tracking_status,
            'reference' => $s->reference,
            'waybill' => $s->waybill,
            'payment_mode' => $s->payment_mode,
            'cod_amount' => (float) $s->cod_amount,
            'total_amount' => (float) $s->total_amount,
            'mode' => $s->mode,
            'weight_grams' => $s->weight_grams,
            'box' => $s->length_cm ? ['length_cm' => $s->length_cm, 'breadth_cm' => $s->breadth_cm, 'height_cm' => $s->height_cm] : null,
            'pickup_location' => $s->pickup_location,
            'expected_delivery_date' => $s->expected_delivery_date?->toDateString(),
            'location' => $s->last_location,
            'last_scan_at' => $s->last_scan_at?->toIso8601String(),
            'last_checked_at' => $s->last_polled_at?->toIso8601String(),
            'tracking_stale' => (bool) $s->tracking_stale,
            'tracking_error' => $s->tracking_error,
            'tracking_url' => $s->waybill ? self::trackingUrl($s->waybill) : null,
            'events' => self::events($s),
            'error' => $s->error,
            'created_by' => $s->creator?->name,
            'created_at' => $s->created_at?->toIso8601String(),
            'cancelled_by' => $s->canceller?->name,
            'cancelled_at' => $s->cancelled_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function events(Shipment $s): array
    {
        if (! $s->relationLoaded('events')) {
            $s->load('events');
        }

        return $s->events->map(fn ($e) => [
            'scan' => $e->scan,
            'scan_type' => $e->scan_type,
            'scanned_at' => $e->scanned_at?->toIso8601String(),
            'location' => $e->location,
            'instructions' => $e->instructions,
        ])->values()->all();
    }
}
