<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Fulfilment\Models\Challan;
use App\Modules\Fulfilment\Services\OrderAllocator;
use App\Modules\Order\Jobs\SendOrderEmail;
use App\Modules\Order\Mail\OrderMail;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Support\OrderTimeline;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShipmentEvent;
use App\Modules\Shipping\Support\DelhiveryTime;
use App\Modules\Shipping\Support\ShipmentStatusMap;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pulls tracking from Delhivery and rolls it up onto orders.
 * Order status changes only happen from a Delhivery scan/status packet — never from
 * booking, a timer, or a stale-flag pass.
 */
class ShipmentTrackingService
{
    public const STALE_AFTER_DAYS = 30;

    public const REPOLL_AFTER_MINUTES = 10;

    public function __construct(private readonly DelhiveryClient $delhivery) {}

    /** @return int flagged rows */
    public function flagStale(): int
    {
        $cutoff = now()->subDays(self::STALE_AFTER_DAYS);

        return Shipment::query()
            ->where('status', Shipment::CREATED)
            ->whereNotNull('waybill')
            ->where('tracking_stale', false)
            ->where(function ($q) {
                $q->whereNull('tracking_status')
                    ->orWhereNotIn('tracking_status', Shipment::TRACK_TERMINAL);
            })
            ->where(function ($q) use ($cutoff) {
                $q->where('last_scan_at', '<', $cutoff)
                    ->orWhere(function ($q) use ($cutoff) {
                        $q->whereNull('last_scan_at')->where('created_at', '<', $cutoff);
                    });
            })
            ->update([
                'tracking_stale' => true,
                'tracking_error' => 'No scan reported in 30 days; automatic polling stopped.',
                'updated_at' => now(),
            ]);
    }

    /** @return int shipments sent to Delhivery */
    public function pollDue(): int
    {
        $ids = Shipment::query()
            ->where('status', Shipment::CREATED)
            ->whereNotNull('waybill')
            ->where('tracking_stale', false)
            ->where(function ($q) {
                $q->whereNull('tracking_status')
                    ->orWhereNotIn('tracking_status', Shipment::TRACK_TERMINAL);
            })
            ->where(function ($q) {
                $q->whereNull('last_polled_at')
                    ->orWhere('last_polled_at', '<', now()->subMinutes(self::REPOLL_AFTER_MINUTES));
            })
            ->orderBy('id')
            ->pluck('waybill', 'id');

        $polled = 0;
        foreach (array_chunk($ids->all(), 50, true) as $chunk) {
            $polled += $this->refreshWaybills($chunk);
        }

        return $polled;
    }

    /** Manual refresh of one shipment, including stale or recently polled rows. */
    public function refresh(Shipment $shipment): Shipment
    {
        if ($shipment->waybill === null || $shipment->waybill === '') {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Only a booked shipment with a waybill can be refreshed.');
        }

        $result = $this->delhivery->trackByWaybills([$shipment->waybill]);
        if (! $result['ok']) {
            abort(Response::HTTP_BAD_GATEWAY, $result['error'] ?? 'Delhivery could not be reached. Try again in a minute.');
        }

        $packet = $result['shipments'][$shipment->waybill] ?? null;
        if ($packet === null) {
            abort(Response::HTTP_BAD_GATEWAY, 'Delhivery did not return tracking for this waybill.');
        }

        $this->applyPacket($shipment, $packet);

        return $shipment->refresh()->load(['events', 'creator', 'canceller']);
    }

    /**
     * @param  array<int, string>  $idToWaybill
     * @return int shipments in this batch
     */
    private function refreshWaybills(array $idToWaybill): int
    {
        if ($idToWaybill === []) {
            return 0;
        }

        $result = $this->delhivery->trackByWaybills(array_values($idToWaybill));
        if (! $result['ok']) {
            return 0;
        }

        $byId = Shipment::query()->whereIn('id', array_keys($idToWaybill))->get()->keyBy('id');
        foreach ($idToWaybill as $id => $awb) {
            $shipment = $byId->get($id);
            $packet = $result['shipments'][$awb] ?? null;
            if ($shipment === null || $packet === null) {
                continue;
            }
            try {
                $this->applyPacket($shipment, $packet);
            } catch (\Throwable $e) {
                $shipment->forceFill([
                    'tracking_error' => mb_substr($e->getMessage(), 0, 255),
                    'last_polled_at' => now(),
                ])->save();
            }
        }

        return count($idToWaybill);
    }

    /** @param  array<string, mixed>  $packet */
    public function applyPacket(Shipment $shipment, array $packet): void
    {
        $orderIds = [];

        DB::transaction(function () use ($shipment, $packet, &$orderIds) {
            /** @var Shipment $shipment */
            $shipment = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            $shipment->last_polled_at = now();

            if (($packet['found'] ?? false) !== true) {
                $shipment->tracking_error = mb_substr((string) ($packet['error'] ?? 'No tracking data for this waybill.'), 0, 255);
                $shipment->save();

                return;
            }

            $hadScan = false;
            foreach ($packet['scans'] ?? [] as $scan) {
                if (! is_array($scan)) {
                    continue;
                }
                $label = trim((string) ($scan['scan'] ?? ''));
                $type = trim((string) ($scan['scan_type'] ?? ''));
                $timeRaw = trim((string) ($scan['scan_datetime'] ?? ''));
                $location = trim((string) ($scan['location'] ?? ''));
                if ($label === '' && $type === '' && $timeRaw === '') {
                    continue;
                }
                $hash = ShipmentEvent::hash($label, $type, $timeRaw, $location);
                $created = ShipmentEvent::query()->firstOrCreate(
                    ['shipment_id' => $shipment->id, 'event_hash' => $hash],
                    [
                        'scan' => mb_substr($label !== '' ? $label : $type, 0, 120),
                        'scan_type' => mb_substr($type, 0, 20) ?: null,
                        'scanned_at' => DelhiveryTime::parse($timeRaw),
                        'location' => mb_substr($location, 0, 120) ?: null,
                        'instructions' => mb_substr(trim((string) ($scan['instructions'] ?? '')), 0, 255) ?: null,
                    ],
                );
                $hadScan = true;
                if ($created->scanned_at !== null && ($shipment->last_scan_at === null || $created->scanned_at->gt($shipment->last_scan_at))) {
                    $shipment->last_scan_at = $created->scanned_at;
                }
            }

            $statusAt = DelhiveryTime::parse($packet['status_at'] ?? null);
            if ($shipment->last_scan_at === null && $statusAt !== null) {
                $shipment->last_scan_at = $statusAt;
            }

            $mapped = ShipmentStatusMap::map(
                isset($packet['status_type']) ? (string) $packet['status_type'] : null,
                isset($packet['status']) ? (string) $packet['status'] : null,
            );

            $next = ShipmentStatusMap::advance($shipment->tracking_status, $mapped);
            $shipment->tracking_status = $next;
            if ($next === ShipmentStatusMap::CANCELLED) {
                $shipment->tracking_error = 'Delhivery shows this shipment as cancelled.';
            } elseif ($mapped === ShipmentStatusMap::CANCELLED) {
                // Already terminal (delivered/rto): keep that status, note the later cancel remark.
                $shipment->tracking_error = 'Delhivery shows this shipment as cancelled.';
            } else {
                $shipment->tracking_error = null;
            }

            $location = trim((string) ($packet['location'] ?? ''));
            if ($location !== '') {
                $shipment->last_location = mb_substr($location, 0, 120);
            }

            $expected = DelhiveryTime::date($packet['expected_delivery_date'] ?? null);
            // Only store a date Delhivery actually sent — never invent an ETA.
            if ($expected !== null) {
                $shipment->expected_delivery_date = $expected;
            }

            if ($hadScan || $statusAt !== null || ($packet['status'] ?? null) || ($packet['status_type'] ?? null)) {
                $shipment->tracking_stale = false;
            }

            $shipment->save();

            $reported = $hadScan || $statusAt !== null || filled($packet['status'] ?? null) || filled($packet['status_type'] ?? null);
            if ($reported && $mapped !== ShipmentStatusMap::CANCELLED && $mapped !== ShipmentStatusMap::BOOKED) {
                $shipment->loadMissing('invoice.items');
                $orderIds = $shipment->invoice->items->pluck('order_id')->unique()->map(fn ($id) => (int) $id)->sort()->values()->all();
            }
        });

        foreach ($orderIds as $orderId) {
            $this->rollupOrder($orderId, $shipment->fresh());
        }
    }

    private function rollupOrder(int $orderId, Shipment $source): void
    {
        $ofdAwb = $source->tracking_status === Shipment::TRACK_OUT_FOR_DELIVERY ? $source->waybill : null;

        DB::transaction(function () use ($orderId) {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            if ($order === null) {
                return;
            }

            // Forward-only: never regress, never touch cancelled/failed (or anything else).
            if (! in_array($order->status, ['processing', 'shipped'], true)) {
                return;
            }

            $shipments = Shipment::query()
                ->whereNotNull('waybill')
                ->where('status', '!=', Shipment::CANCELLED)
                ->whereHas('invoice.items', fn ($q) => $q->where('order_id', $order->id))
                ->get();

            // Advance one legal step at a time so a first "Delivered" scan still
            // records shipped, then delivered, without regressing or skipping emails.
            foreach (['shipped', 'delivered'] as $target) {
                if ($this->targetStatus($order->fresh(), $shipments) !== $target) {
                    continue;
                }
                if ($order->status === $target) {
                    continue;
                }
                $order->update([
                    'status' => $target,
                    'timeline' => OrderTimeline::forStatus(
                        $target,
                        $order->created_at,
                        is_array($order->timeline) ? $order->timeline : null,
                    ),
                ]);
                $order->refresh();
            }
        });

        if ($ofdAwb) {
            $status = Order::query()->whereKey($orderId)->value('status');
            if (in_array($status, ['processing', 'shipped', 'delivered'], true)) {
                $this->claimOfdEmail($orderId, $ofdAwb);
            }
        }
    }

    /**
     * @param  Collection<int, Shipment>  $shipments
     */
    private function targetStatus(Order $order, $shipments): ?string
    {
        if ($shipments->isEmpty()) {
            return null;
        }

        $moved = $shipments->contains(fn (Shipment $s) => in_array($s->tracking_status, [
            Shipment::TRACK_PICKED_UP,
            Shipment::TRACK_IN_TRANSIT,
            Shipment::TRACK_OUT_FOR_DELIVERY,
            Shipment::TRACK_DELIVERED,
            Shipment::TRACK_RTO,
            Shipment::TRACK_UNDELIVERED,
        ], true));

        $allDelivered = $this->everyChallanHasDeliveredShipment($order, $shipments);

        if ($order->status === 'processing' && ($moved || ($allDelivered && OrderAllocator::dispatchBlockedReason($order) === null))) {
            return 'shipped';
        }
        if ($order->status === 'shipped' && $allDelivered && OrderAllocator::dispatchBlockedReason($order) === null) {
            return 'delivered';
        }

        return null;
    }

    /**
     * Every non-cancelled challan on the order must be on an invoice whose
     * active (non-cancelled) shipment is delivered. A later challan with no
     * invoice or shipment must not flip the order to delivered.
     *
     * @param  Collection<int, Shipment>  $shipments
     */
    private function everyChallanHasDeliveredShipment(Order $order, $shipments): bool
    {
        $challans = Challan::query()->where('order_id', $order->id)->get();
        if ($challans->isEmpty()) {
            return false;
        }

        foreach ($challans as $challan) {
            if ($challan->invoice_id === null) {
                return false;
            }
            $active = $shipments
                ->where('invoice_id', $challan->invoice_id)
                ->first(fn (Shipment $s) => $s->status !== Shipment::CANCELLED && $s->status !== Shipment::FAILED);
            if ($active === null || $active->tracking_status !== Shipment::TRACK_DELIVERED) {
                return false;
            }
        }

        return true;
    }

    private function claimOfdEmail(int $orderId, string $awb): void
    {
        $claimed = DB::table('order_notifications')->insertOrIgnore([
            'order_id' => $orderId,
            'event' => OrderMail::OUT_FOR_DELIVERY,
            'context' => mb_substr($awb, 0, 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($claimed !== 1) {
            return;
        }

        $id = (int) DB::table('order_notifications')
            ->where('order_id', $orderId)
            ->where('event', OrderMail::OUT_FOR_DELIVERY)
            ->value('id');

        SendOrderEmail::dispatch($id)->afterCommit();
    }
}
