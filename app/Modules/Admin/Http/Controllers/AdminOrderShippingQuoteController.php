<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Http\Requests\StoreOrderShippingQuoteRequest;
use App\Modules\Order\Models\Order;
use App\Modules\Shipping\Models\OrderShippingQuote;
use App\Modules\Shipping\Services\DelhiveryClient;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Internal shipping-cost tool. Shipping is built into product prices, so a quote is
 * recorded for the team only and never changes the order total, payment or challan.
 */
class AdminOrderShippingQuoteController extends Controller
{
    public function index(string $number): JsonResponse
    {
        $order = $this->findOrder($number);
        $quotes = OrderShippingQuote::query()->with('admin:id,name')
            ->where('order_id', $order->id)->orderByDesc('id')->get();

        return response()->json([
            'data' => $quotes->map(fn (OrderShippingQuote $q) => self::present($q))->all(),
            'branches' => $this->branchOptions($order),
        ]);
    }

    public function store(StoreOrderShippingQuoteRequest $request, string $number, DelhiveryClient $delhivery): JsonResponse
    {
        $order = $this->findOrder($number);
        $branch = (string) $request->validated('branch');

        $options = collect($this->branchOptions($order));
        $option = $options->firstWhere('code', $branch);
        if ($option === null) {
            return response()->json(['message' => 'This order does not ship from that warehouse.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (! preg_match('/^[1-9][0-9]{5}$/', (string) $option['pincode'])) {
            return response()->json(['message' => 'That warehouse has no valid dispatch pincode configured.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $destination = (string) $order->shipping_pincode;
        if (! preg_match('/^[1-9][0-9]{5}$/', $destination)) {
            return response()->json(['message' => 'The order has no valid delivery pincode.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $weight = (int) $request->validated('weight_grams');
        $dims = [
            'length_cm' => $request->validated('length_cm'),
            'breadth_cm' => $request->validated('breadth_cm'),
            'height_cm' => $request->validated('height_cm'),
        ];
        $chargeable = max($weight, self::volumetricGrams($dims));
        $isCod = $order->payment_method === 'cod';
        $codAmount = $isCod ? (float) $option['value'] : 0.0;
        $mode = (string) $request->validated('mode');

        $row = $delhivery->shippingCharges($mode, (string) $option['pincode'], $destination, $chargeable, $isCod ? 'cod' : 'prepaid', $codAmount);
        if ($row === null) {
            return response()->json(['message' => 'Delhivery did not return a price. Nothing was saved; try again.'], Response::HTTP_BAD_GATEWAY);
        }

        $quote = OrderShippingQuote::query()->create([
            'order_id' => $order->id,
            'branch' => $branch,
            'origin_pincode' => (string) $option['pincode'],
            'destination_pincode' => $destination,
            'mode' => $mode,
            'payment_type' => $isCod ? 'cod' : 'prepaid',
            'cod_amount' => $codAmount,
            'weight_grams' => $weight,
            ...$dims,
            'chargeable_grams' => $chargeable,
            'charged_weight_grams' => is_numeric($row['charged_weight'] ?? null) ? (int) $row['charged_weight'] : null,
            'zone' => is_string($row['zone'] ?? null) ? substr($row['zone'], 0, 10) : null,
            'gross_amount' => (float) ($row['gross_amount'] ?? 0),
            'total_amount' => (float) $row['total_amount'],
            'breakdown' => $row,
            'admin_id' => $request->user()?->id,
        ]);

        return response()->json(['data' => self::present($quote->load('admin:id,name'))], Response::HTTP_CREATED);
    }

    /**
     * Warehouses a quote may use. Once approved, only the order's sub-order branches, each
     * valued at its own open lines (the COD amount that warehouse's parcel collects).
     * Before approval, any branch, valued at the whole order.
     *
     * @return list<array{code: string, name: string, pincode: string, pincode_placeholder: bool, value: float, suggested: bool}>
     */
    private function branchOptions(Order $order): array
    {
        $branches = (array) config('branches');
        $subOrders = $order->subOrders()->with('items.orderItem')->get();

        if ($subOrders->isEmpty()) {
            return array_values(array_map(fn (string $code) => [
                'code' => $code,
                'name' => (string) $branches[$code]['name'],
                'pincode' => (string) ($branches[$code]['pincode'] ?? ''),
                'pincode_placeholder' => (bool) ($branches[$code]['pincode_placeholder'] ?? false),
                'value' => round((float) $order->grand_total, 2),
                'suggested' => false,
            ], array_keys($branches)));
        }

        return $subOrders->filter(fn ($s) => isset($branches[$s->branch]))
            ->groupBy('branch')
            ->map(fn ($group, string $code) => [
                'code' => $code,
                'name' => (string) $branches[$code]['name'],
                'pincode' => (string) ($branches[$code]['pincode'] ?? ''),
                'pincode_placeholder' => (bool) ($branches[$code]['pincode_placeholder'] ?? false),
                'value' => round((float) $group->flatMap->items->sum(
                    fn ($item) => max(0, $item->qty - $item->qty_cancelled) * (float) $item->orderItem?->unit_price
                ), 2),
                'suggested' => true,
            ])->values()->all();
    }

    /** Delhivery's volumetric divisor is 5000 (cm³ per kg), i.e. grams = L×B×H ÷ 5. */
    private static function volumetricGrams(array $dims): int
    {
        if (in_array(null, $dims, true)) {
            return 0;
        }

        return (int) ceil(((int) $dims['length_cm'] * (int) $dims['breadth_cm'] * (int) $dims['height_cm']) / 5);
    }

    /** @return array<string, mixed> */
    private static function present(OrderShippingQuote $q): array
    {
        $tax = (array) ($q->breakdown['tax_data'] ?? []);

        return [
            'id' => $q->id,
            'branch' => $q->branch,
            'branch_name' => (string) config("branches.{$q->branch}.name", $q->branch),
            'origin_pincode' => $q->origin_pincode,
            'destination_pincode' => $q->destination_pincode,
            'mode' => $q->mode,
            'payment_type' => $q->payment_type,
            'cod_amount' => (float) $q->cod_amount,
            'weight_grams' => $q->weight_grams,
            'length_cm' => $q->length_cm,
            'breadth_cm' => $q->breadth_cm,
            'height_cm' => $q->height_cm,
            'chargeable_grams' => $q->chargeable_grams,
            'charged_weight_grams' => $q->charged_weight_grams,
            'zone' => $q->zone,
            'gross_amount' => (float) $q->gross_amount,
            'gst_amount' => round(array_sum(array_map('floatval', array_filter($tax, 'is_numeric'))), 2),
            'total_amount' => (float) $q->total_amount,
            'admin' => $q->admin?->name,
            'created_at' => $q->created_at?->toIso8601String(),
        ];
    }

    private function findOrder(string $number): Order
    {
        $order = Order::query()->where('number', $number)->first();
        if (! $order instanceof Order) {
            abort(Response::HTTP_NOT_FOUND, 'Order not found.');
        }

        return $order;
    }
}
