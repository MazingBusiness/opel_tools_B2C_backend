<?php

namespace App\Modules\Shipping\Models;

use App\Modules\Admin\Models\Admin;
use App\Modules\Fulfilment\Models\Invoice;
use App\Modules\Order\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * One Delhivery forward shipment for one invoice (one box).
 *
 * Booking: pending → created | failed | needs_check;  needs_check → created | failed;  created → cancelled.
 * pending, needs_check and created hold the invoice's single active slot.
 * Tracking (tracking_status) is a separate field, filled only from Delhivery scans.
 */
class Shipment extends Model
{
    public const PENDING = 'pending';

    public const CREATED = 'created';

    public const NEEDS_CHECK = 'needs_check';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const ACTIVE = [self::PENDING, self::CREATED, self::NEEDS_CHECK];

    public const TRACK_BOOKED = 'booked';

    public const TRACK_PICKED_UP = 'picked_up';

    public const TRACK_IN_TRANSIT = 'in_transit';

    public const TRACK_OUT_FOR_DELIVERY = 'out_for_delivery';

    public const TRACK_DELIVERED = 'delivered';

    public const TRACK_RTO = 'rto';

    public const TRACK_UNDELIVERED = 'undelivered';

    public const TRACK_CANCELLED = 'cancelled';

    public const TRACK_TERMINAL = [self::TRACK_DELIVERED, self::TRACK_RTO, self::TRACK_CANCELLED];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cod_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'expected_delivery_date' => 'date',
            'last_scan_at' => 'datetime',
            'last_polled_at' => 'datetime',
            'tracking_stale' => 'boolean',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderBy('scanned_at')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'cancelled_by');
    }

    /** Leaves the active slot so the invoice can be shipped again. */
    public function release(string $status, ?string $error = null, array $extra = []): void
    {
        $this->forceFill([...$extra, 'status' => $status, 'active_invoice_id' => null, 'error' => $error])->save();
    }

    /**
     * Attach this order's Delhivery shipments (with waybill) as `trackingShipments`.
     *
     * @param  Collection<int, Order>  $orders
     */
    public static function attachToOrders(Collection $orders, bool $withEvents = false): void
    {
        if ($orders->isEmpty()) {
            return;
        }

        $ids = $orders->map(fn ($order) => $order->id)->all();
        $query = self::query()
            ->whereNotNull('waybill')
            ->whereHas('invoice.items', fn ($q) => $q->whereIn('order_id', $ids))
            ->with(['invoice.items:id,invoice_id,order_id'])
            ->orderBy('id');
        if ($withEvents) {
            $query->with(['events']);
        }

        $byOrder = [];
        foreach ($query->get() as $shipment) {
            foreach ($shipment->invoice->items->pluck('order_id')->unique() as $orderId) {
                $byOrder[(int) $orderId][] = $shipment;
            }
        }

        foreach ($orders as $order) {
            $order->setRelation('trackingShipments', collect($byOrder[$order->id] ?? []));
        }
    }
}
