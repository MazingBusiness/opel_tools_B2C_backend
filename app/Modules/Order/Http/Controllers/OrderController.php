<?php

namespace App\Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Address\Models\Address;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Fulfilment\Support\TaxSnapshot;
use App\Modules\Offer\Services\CartPricingService;
use App\Modules\Order\Http\Requests\StoreOrderRequest;
use App\Modules\Order\Http\Resources\OrderResource;
use App\Modules\Order\Http\Resources\OrderTrackResource;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Services\ZohoPaymentService;
use App\Modules\Order\Support\CustomerOrderTracking;
use App\Modules\Order\Support\OrderTimeline;
use App\Modules\Order\Support\PricesChanged;
use App\Modules\Shipping\Services\PincodeServiceability;
use App\Modules\Shipping\Support\Serviceability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class OrderController extends Controller
{
    private const FREE_SHIPPING_THRESHOLD = 2999.0;

    // Shipping is free until a delivery partner is chosen (decided 2026-11-22).
    private const SHIPPING_FEE = 0.0;

    public function __construct(private ZohoPaymentService $zoho) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with('items')
            ->orderByDesc('id')
            ->paginate(20);
        CustomerOrderTracking::attachToOrders($orders->getCollection(), withEvents: true);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, string $order): OrderResource
    {
        $model = $this->findOwnedOrder($request, $order);
        CustomerOrderTracking::attachToOrders(collect([$model]), withEvents: true);

        return new OrderResource($model);
    }

    /**
     * Public track by order number — masked DTO only.
     */
    public function track(string $number): OrderTrackResource
    {
        $order = Order::query()
            ->with('items')
            ->where('number', $number)
            ->firstOrFail();
        CustomerOrderTracking::attachToOrders(collect([$order]), withEvents: false);

        return new OrderTrackResource($order);
    }

    /**
     * Server-side delivery gate. Unknown (Delhivery down) lets COD through, flagged
     * for admin approval, but blocks online payment so nobody is charged for an
     * address we may not reach.
     *
     * @return array{message: string, reason: string}|null
     */
    private static function serviceabilityRejection(Serviceability $check, bool $isCod): ?array
    {
        if ($check->isUnknown()) {
            return $isCod ? null : [
                'message' => "We couldn't confirm delivery to this pincode right now. Please try again in a few minutes, or choose cash on delivery.",
                'reason' => 'serviceability_unavailable',
            ];
        }
        if (! $check->isServiceable()) {
            return ['message' => "Sorry, we don't deliver to pincode {$check->pincode} yet.", 'reason' => 'pincode_not_serviceable'];
        }
        if ($isCod && ! $check->cod) {
            return ['message' => "Cash on delivery isn't available for pincode {$check->pincode}. Please pay online.", 'reason' => 'cod_not_available'];
        }
        if (! $isCod && ! $check->prepaid) {
            return ['message' => "Online payment isn't available for pincode {$check->pincode}. Please choose cash on delivery.", 'reason' => 'prepaid_not_available'];
        }

        return null;
    }

    public function store(StoreOrderRequest $request, PincodeServiceability $serviceability): JsonResponse
    {
        $user = $request->user();
        $address = Address::query()
            ->where('user_id', $user->id)
            ->whereKey((int) $request->validated('address_id'))
            ->firstOrFail();

        $paymentMethod = (string) ($request->validated('payment_method') ?? 'zoho');
        if (! in_array($paymentMethod, ['zoho', 'cod'], true)) {
            $paymentMethod = 'zoho';
        }
        $isCod = $paymentMethod === 'cod';

        $check = $serviceability->check((string) $address->pincode);
        $rejection = self::serviceabilityRejection($check, $isCod);
        if ($rejection !== null) {
            return response()->json($rejection, 422);
        }

        try {
            $expected = $request->validated('expected_subtotal');
            $order = DB::transaction(function () use ($user, $address, $isCod, $check, $expected) {
                $cartItems = CartItem::query()
                    ->where('user_id', $user->id)
                    ->with(['product', 'variant'])
                    ->lockForUpdate()
                    ->get();

                if ($cartItems->isEmpty()) {
                    throw new RuntimeException('Cart is empty.');
                }

                $lines = [];
                $subtotal = 0.0;
                // Same pricing as the cart (conditional offers, B2B floor), computed once for the whole cart.
                $pricing = app(CartPricingService::class)->price($cartItems, (int) $user->id);
                $itemCount = 0;

                foreach ($cartItems as $cartItem) {
                    $product = $cartItem->product;
                    $variant = $cartItem->variant;
                    if (! $product || ! $variant || ! $product->published || ! $product->approved) {
                        throw new RuntimeException('Cart contains an unavailable item. Update your cart and try again.');
                    }
                    // Effective stock / price (admin overrides merged), recomputed at placement.
                    $stock = $variant->effectiveStock();
                    $qty = min((int) $cartItem->qty, max(0, $stock));
                    if ($qty < 1) {
                        throw new RuntimeException('Cart contains an out-of-stock item.');
                    }
                    // Revalidated now: an offer that ended since the cart was shown is not honoured.
                    $line = $pricing['lines'][(int) $cartItem->id];
                    $unit = (float) $line['unit_price'];
                    $lineTotal = (float) $line['line_total'];
                    $subtotal += $lineTotal;
                    $itemCount += $qty;
                    $lines[] = [
                        'product_id' => $product->id,
                        'variant_id' => $variant->id,
                        'part_no' => $variant->part_no,
                        'title' => (string) $product->name,
                        'image_url' => $variant->thumbnail_img ?: $product->thumbnail_img,
                        'unit_price' => $unit,
                        'base_unit_price' => $line['base_price'],
                        'offer_discount' => $line['offer_discount'],
                        'offer_id' => $line['offer']['id'] ?? null,
                        'offer_name' => $line['offer']['name'] ?? null,
                        ...TaxSnapshot::forProduct($product->id, $variant->id),
                        'qty' => $qty,
                        'line_total' => $lineTotal,
                    ];
                }

                if (abs(round($subtotal, 2) - round((float) $expected, 2)) >= 0.005) {
                    throw new PricesChanged(round($subtotal, 2));
                }

                $shipping = ($subtotal >= self::FREE_SHIPPING_THRESHOLD || $subtotal <= 0)
                    ? 0.0
                    : self::SHIPPING_FEE;
                $grand = round($subtotal + $shipping, 2);

                if ($isCod) {
                    // COD: processing + unpaid; timeline matches paid-path shape (never applyPaid).
                    $placedAt = now();
                    $order = Order::query()->create([
                        'user_id' => $user->id,
                        'number' => $this->nextOrderNumber(),
                        'status' => 'processing',
                        'address_id' => $address->id,
                        'shipping_name' => $address->name,
                        'shipping_phone' => $address->phone,
                        'shipping_line1' => $address->line1,
                        'shipping_line2' => $address->line2,
                        'shipping_city' => $address->city,
                        'shipping_state' => $address->state,
                        'shipping_pincode' => $address->pincode,
                        'serviceability_status' => $check->status,
                        'item_count' => $itemCount,
                        'subtotal' => $subtotal,
                        'shipping_fee' => $shipping,
                        'grand_total' => $grand,
                        'currency' => 'INR',
                        'payment_method' => 'cod',
                        'payment_status' => 'unpaid',
                        'timeline' => OrderTimeline::forStatus('processing', $placedAt, null),
                        'handoff_status' => null,
                    ]);
                } else {
                    $order = Order::query()->create([
                        'user_id' => $user->id,
                        'number' => $this->nextOrderNumber(),
                        'status' => 'pending_payment',
                        'address_id' => $address->id,
                        'shipping_name' => $address->name,
                        'shipping_phone' => $address->phone,
                        'shipping_line1' => $address->line1,
                        'shipping_line2' => $address->line2,
                        'shipping_city' => $address->city,
                        'shipping_state' => $address->state,
                        'shipping_pincode' => $address->pincode,
                        'serviceability_status' => $check->status,
                        'item_count' => $itemCount,
                        'subtotal' => $subtotal,
                        'shipping_fee' => $shipping,
                        'grand_total' => $grand,
                        'currency' => 'INR',
                        'payment_method' => 'zoho',
                        'payment_status' => 'unpaid',
                        'timeline' => OrderTimeline::initialPending(),
                        'handoff_status' => null,
                    ]);
                }

                // Future B2B handoff (not built): send order_items.unit_price (the price
                // paid) with RAW B2B identifiers (product/variant ids, part_no, which is
                // never overridable). See config('catalog.b2b_handoff').
                foreach ($lines as $line) {
                    $order->items()->create($line);
                }

                // Clear cart only on successful COD place (Zoho waits until paid).
                if ($isCod) {
                    CartItem::query()->where('user_id', $user->id)->delete();
                }

                return $order->load('items');
            });
        } catch (PricesChanged $e) {
            return response()->json([
                'message' => 'Prices in your cart have changed. Please review your cart and try again.',
                'reason' => 'prices_changed',
                'subtotal' => $e->subtotal,
            ], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($isCod) {
            return (new OrderResource($order))
                ->response()
                ->setStatusCode(201);
        }

        try {
            $link = $this->zoho->createPaymentLink($order, [
                'email' => $user->email,
                'phone' => $order->shipping_phone,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'data' => new OrderResource($order),
                'meta' => [
                    'auth_required' => str_contains($e->getMessage(), 'OAuth required'),
                ],
            ], 503);
        }

        $order->update([
            'payment_link_url' => $link['url'],
            'payment_link_id' => $link['payment_link_id'],
            'payment_link_expires_at' => $link['expires_at'],
            'payment_status' => 'pending',
        ]);

        return (new OrderResource($order->fresh('items')))
            ->additional([
                'meta' => [
                    'payment_url' => $link['url'],
                ],
            ])
            ->response()
            ->setStatusCode(201);
    }

    public function paymentStatus(Request $request, string $order): JsonResponse
    {
        $model = $this->findOwnedOrder($request, $order);

        if ($model->payment_method === 'cod') {
            return response()->json([
                'message' => 'Payment status polling is not available for cash-on-delivery orders.',
            ], 422);
        }

        // Confirm with Zoho when still unpaid/pending — never trust client/webhook alone.
        if (
            $model->payment_status !== 'paid'
            && filled($model->payment_link_id)
        ) {
            $remote = $this->zoho->fetchPaymentLink((string) $model->payment_link_id);
            if (is_array($remote)) {
                if ($this->zoho->isPaidStatus($remote['status'])) {
                    OrderTimeline::applyPaid($model, $remote['payment_id'] ?? null);
                    $model->refresh();
                } elseif ($this->zoho->isFailedStatus($remote['status'])) {
                    $model->update([
                        'status' => 'failed',
                        'payment_status' => 'failed',
                        'timeline' => OrderTimeline::forStatus(
                            'failed',
                            $model->created_at,
                            is_array($model->timeline) ? $model->timeline : null,
                        ),
                    ]);
                    $model->refresh();
                }
            }
        }

        return response()->json([
            'data' => [
                'id' => $model->number,
                'db_id' => $model->id,
                'number' => $model->number,
                'status' => $model->status,
                'payment_status' => $model->payment_status,
                'paid_at' => $model->paid_at?->toIso8601String(),
                'timeline' => is_array($model->timeline)
                    ? $model->timeline
                    : OrderTimeline::forStatus((string) $model->status, $model->created_at, null),
            ],
        ]);
    }

    private function findOwnedOrder(Request $request, string $order): Order
    {
        $query = Order::query()
            ->where('user_id', $request->user()->id)
            ->with('items');

        if (ctype_digit($order)) {
            return $query->whereKey((int) $order)->firstOrFail();
        }

        return $query->where('number', $order)->firstOrFail();
    }

    private function nextOrderNumber(): string
    {
        return 'OPL-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
    }
}
