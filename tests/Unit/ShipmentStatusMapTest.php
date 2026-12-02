<?php

namespace Tests\Unit;

use App\Modules\Shipping\Support\DelhiveryTime;
use App\Modules\Shipping\Support\ShipmentStatusMap;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipmentStatusMapTest extends TestCase
{
    #[DataProvider('pairs')]
    public function test_maps_status_type_and_status_together(string $type, string $status, string $expected): void
    {
        $this->assertSame($expected, ShipmentStatusMap::map($type, $status));
    }

    /** @return array<string, list<string>> */
    public static function pairs(): array
    {
        return [
            'manifested stays booked' => ['UD', 'Manifested', ShipmentStatusMap::BOOKED],
            'not picked stays booked' => ['UD', 'Not Picked', ShipmentStatusMap::BOOKED],
            'picked up is picked_up' => ['PU', 'Picked Up', ShipmentStatusMap::PICKED_UP],
            'in transit UD' => ['UD', 'In Transit', ShipmentStatusMap::IN_TRANSIT],
            'out for delivery' => ['UD', 'Out for Delivery', ShipmentStatusMap::OUT_FOR_DELIVERY],
            'dispatched is ofd' => ['UD', 'Dispatched', ShipmentStatusMap::OUT_FOR_DELIVERY],
            'delivered DL' => ['DL', 'Delivered', ShipmentStatusMap::DELIVERED],
            'rto type RT' => ['RT', 'Returned', ShipmentStatusMap::RTO],
            'rto mention wins over DL' => ['DL', 'RTO', ShipmentStatusMap::RTO],
            'rto initiated wins over UD' => ['UD', 'RTO Initiated', ShipmentStatusMap::RTO],
            'cancelled CN' => ['CN', 'Cancelled', ShipmentStatusMap::CANCELLED],
            'undelivered attempt' => ['UD', 'Undelivered', ShipmentStatusMap::UNDELIVERED],
            'not delivered is not delivered' => ['UD', 'Not Delivered', ShipmentStatusMap::UNDELIVERED],
            'delivery failed wording' => ['UD', 'Delivery Failed', ShipmentStatusMap::UNDELIVERED],
            'pending stays booked when first seen' => ['UD', 'Pending', ShipmentStatusMap::BOOKED],
        ];
    }

    public function test_advance_never_returns_to_booked_or_leaves_delivered_or_rto(): void
    {
        $this->assertSame(ShipmentStatusMap::PICKED_UP, ShipmentStatusMap::advance('booked', ShipmentStatusMap::PICKED_UP));
        $this->assertSame(ShipmentStatusMap::PICKED_UP, ShipmentStatusMap::advance('picked_up', ShipmentStatusMap::BOOKED));
        $this->assertSame(ShipmentStatusMap::IN_TRANSIT, ShipmentStatusMap::advance('picked_up', ShipmentStatusMap::IN_TRANSIT));
        $this->assertSame(ShipmentStatusMap::IN_TRANSIT, ShipmentStatusMap::advance('in_transit', ShipmentStatusMap::PICKED_UP));
        $this->assertSame(ShipmentStatusMap::OUT_FOR_DELIVERY, ShipmentStatusMap::advance('out_for_delivery', ShipmentStatusMap::PICKED_UP));
        $this->assertSame(ShipmentStatusMap::UNDELIVERED, ShipmentStatusMap::advance('undelivered', ShipmentStatusMap::PICKED_UP));
        $this->assertSame(ShipmentStatusMap::IN_TRANSIT, ShipmentStatusMap::advance('in_transit', ShipmentStatusMap::BOOKED));
        $this->assertSame(ShipmentStatusMap::IN_TRANSIT, ShipmentStatusMap::advance('in_transit', ShipmentStatusMap::IN_TRANSIT));
        $this->assertSame(ShipmentStatusMap::OUT_FOR_DELIVERY, ShipmentStatusMap::advance('in_transit', ShipmentStatusMap::OUT_FOR_DELIVERY));
        $this->assertSame(ShipmentStatusMap::UNDELIVERED, ShipmentStatusMap::advance('out_for_delivery', ShipmentStatusMap::UNDELIVERED));
        $this->assertSame(ShipmentStatusMap::IN_TRANSIT, ShipmentStatusMap::advance('undelivered', ShipmentStatusMap::IN_TRANSIT));
        $this->assertSame(ShipmentStatusMap::DELIVERED, ShipmentStatusMap::advance('delivered', ShipmentStatusMap::IN_TRANSIT));
        $this->assertSame(ShipmentStatusMap::DELIVERED, ShipmentStatusMap::advance('delivered', ShipmentStatusMap::RTO));
        $this->assertSame(ShipmentStatusMap::RTO, ShipmentStatusMap::advance('rto', ShipmentStatusMap::DELIVERED));
        $this->assertSame(ShipmentStatusMap::BOOKED, ShipmentStatusMap::advance('booked', ShipmentStatusMap::BOOKED));
        $this->assertSame(ShipmentStatusMap::CANCELLED, ShipmentStatusMap::advance('in_transit', ShipmentStatusMap::CANCELLED));
    }

    public function test_delhivery_timestamps_are_parsed_as_kolkata(): void
    {
        $parsed = DelhiveryTime::parse('2026-11-30 15:10:00');
        $this->assertNotNull($parsed);
        $this->assertSame('Asia/Kolkata', $parsed->timezoneName);
        $this->assertSame('2026-11-30 15:10:00', $parsed->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 09:40:00', $parsed->copy()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05', DelhiveryTime::date('2026-12-05 00:00:00'));
        $this->assertNull(DelhiveryTime::parse(''));
        $this->assertNull(DelhiveryTime::parse('0000-00-00 00:00:00'));
    }
}
