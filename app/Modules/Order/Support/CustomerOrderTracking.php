<?php

namespace App\Modules\Order\Support;

use App\Modules\Order\Models\Order;
use App\Modules\Shipping\Models\Shipment;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer-facing order status and 5-step tracking timeline.
 *
 * Admin keeps orders.status (pending_payment -> processing -> shipped -> delivered).
 * Customers see:
 *   processing -> packed (when invoiced) -> picked_up (Delhivery PU) -> in_transit (Delhivery movement/OFD) -> completed (delivered).
 */
final class CustomerOrderTracking
{
    private const INVOICED_AT_ATTR = '_customer_invoiced_at';

    /**
     * Batch-attach Delhivery shipments and earliest invoice timestamp to orders (no N+1).
     *
     * @param  Collection<int, Order>  $orders
     */
    public static function attachToOrders(Collection $orders, bool $withEvents = false): void
    {
        if ($orders->isEmpty()) {
            return;
        }

        Shipment::attachToOrders($orders, withEvents: $withEvents);

        $ids = $orders->map(fn (Order $o) => $o->id)->all();
        $invoicedMap = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->whereIn('invoice_items.order_id', $ids)
            ->groupBy('invoice_items.order_id')
            ->selectRaw('invoice_items.order_id, MIN(invoices.created_at) as first_invoiced_at')
            ->pluck('first_invoiced_at', 'order_id');

        foreach ($orders as $order) {
            $raw = $invoicedMap[$order->id] ?? null;
            $order->setAttribute(self::INVOICED_AT_ATTR, $raw ? Carbon::parse($raw) : false);
        }
    }

    /**
     * @return array{status: string, timeline: list<array{key: string, label: string, at: string, done: bool, current: bool}>}
     */
    public static function present(Order $order): array
    {
        $status = self::statusFor($order);
        $timeline = self::timelineFor($order, $status);

        return [
            'status' => $status,
            'timeline' => $timeline,
        ];
    }

    public static function statusFor(Order $order): string
    {
        $raw = (string) $order->status;

        if (in_array($raw, ['pending_payment', 'failed', 'cancelled'], true)) {
            return $raw;
        }

        if ($raw === 'delivered') {
            return 'completed';
        }

        $shipments = self::activeShipments($order);

        $hasTransit = $shipments->contains(fn (Shipment $s) => in_array($s->tracking_status, [
            Shipment::TRACK_IN_TRANSIT,
            Shipment::TRACK_OUT_FOR_DELIVERY,
            Shipment::TRACK_UNDELIVERED,
            Shipment::TRACK_RTO,
            Shipment::TRACK_DELIVERED,
        ], true));

        if ($hasTransit) {
            return 'in_transit';
        }

        $hasPickedUp = $shipments->contains(fn (Shipment $s) => $s->tracking_status === Shipment::TRACK_PICKED_UP);
        if ($hasPickedUp) {
            return 'picked_up';
        }

        // Manual admin "shipped" without Delhivery transit scans still advances past Packed.
        if ($raw === 'shipped') {
            return 'in_transit';
        }

        if (self::invoicedAt($order) !== null || $shipments->isNotEmpty()) {
            return 'packed';
        }

        return 'processing';
    }

    /**
     * @return list<array{key: string, label: string, at: string, done: bool, current: bool}>
     */
    public static function timelineFor(Order $order, string $customerStatus): array
    {
        $existing = is_array($order->timeline) ? $order->timeline : [];
        $placedAt = self::formatTime($order->created_at);
        $invoicedAt = self::formatTime(self::invoicedAt($order));

        $existingAt = static function (string $key) use ($existing): string {
            foreach ($existing as $step) {
                if (($step['key'] ?? '') === $key && filled($step['at'] ?? null)) {
                    return (string) $step['at'];
                }
            }

            return '';
        };

        $placedLabel = $existingAt('placed') ?: $placedAt;
        $packedLabel = $invoicedAt ?: $existingAt('packed');
        $shippedLabel = $existingAt('shipped');
        $deliveredLabel = $existingAt('delivered');

        return match ($customerStatus) {
            'pending_payment', 'failed', 'cancelled' => [
                self::step('placed', 'Order placed', $placedLabel, $customerStatus !== 'pending_payment', false),
                self::step('packed', 'Packed', '', false, false),
                self::step('picked_up', 'Order Picked Up', '', false, false),
                self::step('in_transit', 'In Transit', '', false, false),
                self::step('completed', 'Completed', '', false, false),
            ],
            'processing' => [
                self::step('placed', 'Order placed', $placedLabel, true, false),
                self::step('packed', 'Packed', '', false, true),
                self::step('picked_up', 'Order Picked Up', '', false, false),
                self::step('in_transit', 'In Transit', '', false, false),
                self::step('completed', 'Completed', '', false, false),
            ],
            'packed' => [
                self::step('placed', 'Order placed', $placedLabel, true, false),
                self::step('packed', 'Packed', $packedLabel ?: $placedLabel, true, false),
                self::step('picked_up', 'Order Picked Up', '', false, true),
                self::step('in_transit', 'In Transit', '', false, false),
                self::step('completed', 'Completed', '', false, false),
            ],
            'picked_up' => [
                self::step('placed', 'Order placed', $placedLabel, true, false),
                self::step('packed', 'Packed', $packedLabel ?: $placedLabel, true, false),
                self::step('picked_up', 'Order Picked Up', $shippedLabel ?: $packedLabel ?: $placedLabel, true, false),
                self::step('in_transit', 'In Transit', '', false, true),
                self::step('completed', 'Completed', '', false, false),
            ],
            'in_transit' => [
                self::step('placed', 'Order placed', $placedLabel, true, false),
                self::step('packed', 'Packed', $packedLabel ?: $placedLabel, true, false),
                self::step('picked_up', 'Order Picked Up', $shippedLabel ?: $packedLabel ?: $placedLabel, true, false),
                self::step('in_transit', 'In Transit', $shippedLabel ?: $packedLabel ?: $placedLabel, true, false),
                self::step('completed', 'Completed', '', false, true),
            ],
            'completed' => [
                self::step('placed', 'Order placed', $placedLabel, true, false),
                self::step('packed', 'Packed', $packedLabel ?: $placedLabel, true, false),
                self::step('picked_up', 'Order Picked Up', $shippedLabel ?: $packedLabel ?: $placedLabel, true, false),
                self::step('in_transit', 'In Transit', $shippedLabel ?: $packedLabel ?: $placedLabel, true, false),
                self::step('completed', 'Completed', $deliveredLabel ?: $shippedLabel ?: $placedLabel, true, false),
            ],
            default => [
                self::step('placed', 'Order placed', '', false, false),
                self::step('packed', 'Packed', '', false, false),
                self::step('picked_up', 'Order Picked Up', '', false, false),
                self::step('in_transit', 'In Transit', '', false, false),
                self::step('completed', 'Completed', '', false, false),
            ],
        };
    }

    /** @return Collection<int, Shipment> */
    private static function activeShipments(Order $order): Collection
    {
        if (! $order->relationLoaded('trackingShipments')) {
            return collect();
        }

        return $order->trackingShipments
            ->filter(fn (Shipment $s) => ! in_array($s->status, [Shipment::CANCELLED, Shipment::FAILED], true)
                && $s->tracking_status !== Shipment::TRACK_CANCELLED)
            ->values();
    }

    private static function invoicedAt(Order $order): ?CarbonInterface
    {
        $cached = $order->getAttributes()[self::INVOICED_AT_ATTR] ?? null;
        if ($cached instanceof CarbonInterface) {
            return $cached;
        }
        if ($cached === false) {
            return null;
        }

        // Fallback when resource is rendered outside attachToOrders().
        $raw = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoice_items.order_id', $order->id)
            ->min('invoices.created_at');

        $parsed = $raw ? Carbon::parse($raw) : null;
        $order->setAttribute(self::INVOICED_AT_ATTR, $parsed ?? false);

        return $parsed;
    }

    private static function formatTime(?CarbonInterface $at): string
    {
        return $at?->timezone(config('app.timezone'))->format('j M, g:i A') ?? '';
    }

    /**
     * @return array{key: string, label: string, at: string, done: bool, current: bool}
     */
    private static function step(string $key, string $label, string $at, bool $done, bool $current): array
    {
        return compact('key', 'label', 'at', 'done', 'current');
    }
}
