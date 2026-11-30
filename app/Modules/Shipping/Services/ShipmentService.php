<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Fulfilment\Models\Invoice;
use App\Modules\Fulfilment\Support\Branches;
use App\Modules\Order\Models\Order;
use App\Modules\Shipping\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Books one Delhivery parcel per invoice. A pending row claims the invoice before
 * the API call, so a double click or a timeout can never book two parcels.
 * Order status and customer emails are untouched: "shipped" stays a manual step.
 */
class ShipmentService
{
    /** A "not found" lookup only proves a booking failed once the row is this old. */
    private const NOT_FOUND_TRUSTED_AFTER_MINUTES = 10;

    public function __construct(private readonly DelhiveryClient $delhivery) {}

    /** @param  array{mode: string, weight_grams: int, length_cm?: ?int, breadth_cm?: ?int, height_cm?: ?int}  $box */
    public function create(int $invoiceId, array $box, int $adminId): Shipment
    {
        [$shipment, $payload] = DB::transaction(function () use ($invoiceId, $box, $adminId) {
            /** @var Invoice $invoice */
            $invoice = Invoice::query()->with('items')->lockForUpdate()->findOrFail($invoiceId);

            $branch = Branches::all()[$invoice->branch] ?? null;
            $pickup = trim((string) ($branch['delhivery_pickup'] ?? ''));
            if ($branch === null || ($branch['pincode_placeholder'] ?? true) || $pickup === '') {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, "Warehouse {$invoice->branch} has no real pincode or Delhivery pickup name set yet.");
            }
            if (Shipment::query()->where('active_invoice_id', $invoice->id)->exists()) {
                abort(Response::HTTP_CONFLICT, 'This invoice already has a shipment. Reload to see it.');
            }

            $methods = Order::query()->whereIn('id', $invoice->items->pluck('order_id')->unique())->pluck('payment_method')
                ->map(fn ($m) => $m === 'cod')->unique();
            if ($methods->count() !== 1) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'This invoice mixes COD and prepaid orders; Delhivery cannot ship it as one parcel.');
            }
            $isCod = (bool) $methods->first();
            $total = round((float) $invoice->grand_total, 2);

            $attempt = Shipment::query()->where('invoice_id', $invoice->id)->count() + 1;
            $shipment = Shipment::query()->create([
                'invoice_id' => $invoice->id,
                'active_invoice_id' => $invoice->id,
                'branch' => $invoice->branch,
                'status' => Shipment::PENDING,
                // Delhivery refuses a reused order id, so each retry gets its own reference.
                'reference' => $attempt === 1 ? $invoice->number : "{$invoice->number}-{$attempt}",
                'pickup_location' => $pickup,
                'payment_mode' => $isCod ? 'COD' : 'Prepaid',
                'cod_amount' => $isCod ? $total : 0,
                'total_amount' => $total,
                'mode' => $box['mode'],
                'weight_grams' => $box['weight_grams'],
                'length_cm' => $box['length_cm'] ?? null,
                'breadth_cm' => $box['breadth_cm'] ?? null,
                'height_cm' => $box['height_cm'] ?? null,
                'created_by' => $adminId,
            ]);

            return [$shipment, $this->payload($invoice, $shipment)];
        });

        $result = $this->delhivery->createShipment($payload, $shipment->pickup_location);

        // Only settle a row that is still pending: a concurrent check may have moved it already.
        Shipment::query()->whereKey($shipment->id)->where('status', Shipment::PENDING)->update(match ($result['outcome']) {
            'created' => ['status' => Shipment::CREATED, 'waybill' => $result['waybill'], 'error' => null, 'tracking_status' => Shipment::TRACK_BOOKED],
            'rejected' => ['status' => Shipment::FAILED, 'active_invoice_id' => null, 'error' => $result['error']],
            default => ['status' => Shipment::NEEDS_CHECK, 'error' => $result['error']],
        });

        return $shipment->refresh();
    }

    /** Settles a pending / needs_check shipment by asking Delhivery whether the reference exists. */
    public function check(Shipment $shipment): Shipment
    {
        if (! in_array($shipment->status, [Shipment::PENDING, Shipment::NEEDS_CHECK], true)) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Only an unconfirmed shipment can be checked.');
        }

        $found = $this->delhivery->findByReference($shipment->reference);
        if ($found['found'] === null) {
            abort(Response::HTTP_BAD_GATEWAY, 'Delhivery could not be reached. Try again in a minute.');
        }

        if ($found['found'] && ! $found['cancelled']) {
            $shipment->forceFill([
                'status' => Shipment::CREATED,
                'waybill' => $found['waybill'],
                'error' => null,
                'tracking_status' => $shipment->tracking_status ?: Shipment::TRACK_BOOKED,
            ])->save();
        } elseif ($found['found']) {
            $shipment->release(Shipment::CANCELLED, 'Delhivery shows this shipment as cancelled.', ['waybill' => $found['waybill']]);
        } elseif ($shipment->created_at->gt(now()->subMinutes(self::NOT_FOUND_TRUSTED_AFTER_MINUTES))) {
            // Fresh bookings may not be searchable yet, or the create call may still be running.
            $shipment->forceFill(['status' => Shipment::NEEDS_CHECK, 'error' => 'Not visible at Delhivery yet. Check again in a few minutes.'])->save();
        } else {
            $shipment->release(Shipment::FAILED, 'Delhivery has no shipment with this reference; it was not booked.');
        }

        return $shipment->refresh();
    }

    public function cancel(Shipment $shipment, int $adminId): Shipment
    {
        if ($shipment->status !== Shipment::CREATED || $shipment->waybill === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Only a booked shipment can be cancelled.');
        }
        if (($shipment->tracking_status ?? Shipment::TRACK_BOOKED) !== Shipment::TRACK_BOOKED) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'This shipment has already been picked up and can no longer be cancelled here.');
        }

        $result = $this->delhivery->cancelShipment($shipment->waybill);
        if (! $result['ok']) {
            abort(Response::HTTP_BAD_GATEWAY, 'Delhivery did not cancel it: '.$result['error']);
        }
        $shipment->release(Shipment::CANCELLED, null, ['cancelled_by' => $adminId, 'cancelled_at' => now()]);

        return $shipment->refresh();
    }

    /** @return array<string, mixed> */
    private function payload(Invoice $invoice, Shipment $shipment): array
    {
        $digits = preg_replace('/\D+/', '', (string) $invoice->billing_phone) ?? '';
        $items = $invoice->items;

        return array_filter([
            'name' => $invoice->billing_name,
            'add' => trim($invoice->billing_line1.' '.$invoice->billing_line2),
            'pin' => (string) $invoice->billing_pincode,
            'city' => $invoice->billing_city,
            'state' => $invoice->billing_state,
            'country' => 'India',
            'phone' => substr($digits, -10),
            'order' => $shipment->reference,
            'seller_inv' => $invoice->number,
            'order_date' => $invoice->created_at?->toDateTimeString(),
            'payment_mode' => $shipment->payment_mode,
            'cod_amount' => (string) $shipment->cod_amount,
            'total_amount' => (string) $shipment->total_amount,
            'products_desc' => mb_substr($items->pluck('title')->implode(', '), 0, 200),
            'hsn_code' => $items->pluck('hsn')->filter()->unique()->implode(','),
            'quantity' => (string) $items->sum('qty'),
            'weight' => (string) $shipment->weight_grams,
            'shipment_length' => $shipment->length_cm,
            'shipment_width' => $shipment->breadth_cm,
            'shipment_height' => $shipment->height_cm,
            'shipping_mode' => $shipment->mode === 'express' ? 'Express' : 'Surface',
            'waybill' => '',
        ], fn ($v) => $v !== null);
    }
}
