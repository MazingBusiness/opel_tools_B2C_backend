<?php

namespace App\Modules\Shipping\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Support\AdminAccess;
use App\Modules\Fulfilment\Models\Invoice;
use App\Modules\Fulfilment\Support\Branches;
use App\Modules\Shipping\Http\Requests\StorePickupRequest;
use App\Modules\Shipping\Http\Requests\StoreShipmentRequest;
use App\Modules\Shipping\Models\PickupRequest;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Services\DelhiveryClient;
use App\Modules\Shipping\Services\ShipmentService;
use App\Modules\Shipping\Services\ShipmentTrackingService;
use App\Modules\Shipping\Support\ShipmentPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminShipmentController extends Controller
{
    public function __construct(private readonly ShipmentService $shipments) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $invoice = $this->invoice($request, $id);
        $branch = Branches::all()[$invoice->branch] ?? [];

        return response()->json([
            'data' => Shipment::query()->where('invoice_id', $invoice->id)->with(['creator:id,name', 'canceller:id,name', 'events'])
                ->orderByDesc('id')->get()->map(fn (Shipment $s) => $this->present($s))->values(),
            'ready' => ! ($branch['pincode_placeholder'] ?? true) && trim((string) ($branch['delhivery_pickup'] ?? '')) !== '',
        ]);
    }

    public function store(StoreShipmentRequest $request, int $id): JsonResponse
    {
        $invoice = $this->invoice($request, $id);
        $shipment = $this->shipments->create($invoice->id, $request->validated(), AdminAccess::admin($request)->id);

        return response()->json(['data' => $this->present($shipment->load('creator:id,name'))], Response::HTTP_CREATED);
    }

    public function check(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->shipments->check($this->shipment($request, $id)))]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $shipment = $this->shipments->cancel($this->shipment($request, $id), AdminAccess::admin($request)->id);

        return response()->json(['data' => $this->present($shipment->load(['creator:id,name', 'canceller:id,name']))]);
    }

    public function label(Request $request, int $id, DelhiveryClient $delhivery): JsonResponse
    {
        $shipment = $this->shipment($request, $id);
        if ($shipment->status !== Shipment::CREATED || $shipment->waybill === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Labels exist only for booked shipments.');
        }
        $url = $delhivery->packingSlipUrl($shipment->waybill);
        if ($url === null) {
            abort(Response::HTTP_BAD_GATEWAY, 'Delhivery did not return the label. Try again in a minute.');
        }

        return response()->json(['data' => ['url' => $url]]);
    }

    public function refreshTracking(Request $request, int $id, ShipmentTrackingService $tracking): JsonResponse
    {
        $shipment = $tracking->refresh($this->shipment($request, $id));

        return response()->json(['data' => $this->present($shipment)]);
    }

    public function pickups(Request $request): JsonResponse
    {
        $query = PickupRequest::query()->with('creator:id,name')->orderByDesc('pickup_date')->orderByDesc('id')->limit(50);
        AdminAccess::scopeBranches($query, $request);

        return response()->json(['data' => $query->get()->map(fn (PickupRequest $p) => [
            'id' => $p->id,
            'branch' => $p->branch,
            'pickup_location' => $p->pickup_location,
            'pickup_date' => $p->pickup_date->toDateString(),
            'pickup_time' => $p->pickup_time,
            'package_count' => $p->package_count,
            'delhivery_pickup_id' => $p->delhivery_pickup_id,
            'created_by' => $p->creator?->name,
            'created_at' => $p->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function requestPickup(StorePickupRequest $request, DelhiveryClient $delhivery): JsonResponse
    {
        $data = $request->validated();
        AdminAccess::assertBranch($request, $data['branch']);
        $branch = Branches::all()[$data['branch']];
        $pickup = trim((string) ($branch['delhivery_pickup'] ?? ''));
        if (($branch['pincode_placeholder'] ?? true) || $pickup === '') {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, "Warehouse {$data['branch']} has no real pincode or Delhivery pickup name set yet.");
        }

        if (PickupRequest::query()->where('branch', $data['branch'])->whereDate('pickup_date', $data['pickup_date'])->exists()) {
            abort(Response::HTTP_CONFLICT, 'A pickup is already requested for this warehouse on that date.');
        }

        $time = $data['pickup_time'].':00';
        $result = $delhivery->requestPickup($pickup, $data['pickup_date'], $time, (int) $data['package_count']);
        if (! $result['ok']) {
            abort(Response::HTTP_BAD_GATEWAY, 'Delhivery did not schedule the pickup: '.$result['error']);
        }

        $row = PickupRequest::query()->create([
            'branch' => $data['branch'],
            'pickup_location' => $pickup,
            'pickup_date' => $data['pickup_date'],
            'pickup_time' => $time,
            'package_count' => $data['package_count'],
            'delhivery_pickup_id' => $result['pickup_id'],
            'created_by' => AdminAccess::admin($request)->id,
        ]);

        return response()->json(['data' => ['id' => $row->id, 'delhivery_pickup_id' => $row->delhivery_pickup_id]], Response::HTTP_CREATED);
    }

    private function invoice(Request $request, int $id): Invoice
    {
        $invoice = Invoice::query()->findOrFail($id);
        AdminAccess::assertBranch($request, $invoice->branch);

        return $invoice;
    }

    private function shipment(Request $request, int $id): Shipment
    {
        $shipment = Shipment::query()->findOrFail($id);
        AdminAccess::assertBranch($request, $shipment->branch);

        return $shipment;
    }

    /** @return array<string, mixed> */
    private function present(Shipment $s): array
    {
        return ShipmentPresenter::admin($s);
    }
}
