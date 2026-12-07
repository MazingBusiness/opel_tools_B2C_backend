<?php

namespace App\Modules\Fulfilment\Jobs;

use App\Modules\Fulfilment\Models\SubOrderItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Push a newly allocated B2C sub-order line to B2B Purchase Bag (POST /purchase-bag).
 * Dispatched after commit so a slow or failing B2B call never blocks allocation.
 * Never logs the B2B bearer token.
 */
class PushPurchaseBagToB2b implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public function __construct(
        public int $subOrderItemId,
        public int $pendingOrderQty,
    ) {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(): void
    {
        $item = SubOrderItem::query()
            ->with(['subOrder.order'])
            ->find($this->subOrderItemId);

        if (! $item || ! $item->subOrder || ! $item->subOrder->order) {
            return;
        }

        $sub = $item->subOrder;
        $order = $sub->order;

        $baseUrl = rtrim((string) config('b2b_api.base_url'), '/');
        $token = (string) config('b2b_api.token');
        $branchName = (string) config("branches.{$sub->branch}.name", '');
        $orderNo = filled($sub->number) ? $sub->number : $order->number;

        if ($baseUrl === '' || $token === '' || $branchName === '' || blank($item->part_no)) {
            Log::warning('[B2bPurchaseBag] Skipping push due to missing config or part_no', [
                'sub_order_item_id' => $item->id,
                'order_no' => $orderNo,
                'branch' => $sub->branch,
                'part_no' => $item->part_no,
            ]);

            return;
        }

        $orderDate = ($order->created_at ?? now())->copy()->timezone('Asia/Kolkata')->toDateString();
        $customerName = filled($order->shipping_name) ? $order->shipping_name : 'B2C Customer';

        $payload = [
            'branch' => $branchName,
            'order_date' => $orderDate,
            'order_no' => $orderNo,
            'part_no' => $item->part_no,
            'customer_name' => $customerName,
            'order_qty' => (int) $item->qty,
            'pending_order_qty' => max((int) $item->qty, $this->pendingOrderQty),
        ];

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('b2b_api.timeout', 5))
                ->post($baseUrl.'/purchase-bag', $payload);
        } catch (ConnectionException $e) {
            Log::warning('[B2bPurchaseBag] Connection failed', [
                'sub_order_item_id' => $item->id,
                'order_no' => $orderNo,
                'branch' => $branchName,
                'part_no' => $item->part_no,
                'error' => Str::limit($e->getMessage(), 300),
            ]);
            $this->retryIfAllowed();

            return;
        }

        $body = $response->json();
        if ($response->successful() && is_array($body) && ($body['res'] ?? false) === true) {
            return;
        }

        $status = $response->status();
        $msg = is_array($body) && is_string($body['msg'] ?? null) ? Str::limit($body['msg'], 300) : null;

        Log::error('[B2bPurchaseBag] Push rejected', [
            'sub_order_item_id' => $item->id,
            'order_no' => $orderNo,
            'branch' => $branchName,
            'part_no' => $item->part_no,
            'status' => $status,
            'msg' => $msg,
        ]);

        if (! in_array($status, [401, 422], true)) {
            $this->retryIfAllowed();
        }
    }

    private function retryIfAllowed(): void
    {
        if ($this->job && $this->attempts() < $this->tries) {
            $this->release($this->backoff()[$this->attempts() - 1] ?? 900);
        }
    }
}
