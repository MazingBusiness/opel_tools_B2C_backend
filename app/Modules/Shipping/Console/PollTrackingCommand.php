<?php

namespace App\Modules\Shipping\Console;

use App\Modules\Shipping\Services\ShipmentTrackingService;
use Illuminate\Console\Command;

class PollTrackingCommand extends Command
{
    protected $signature = 'shipping:poll-tracking';

    protected $description = 'Refresh Delhivery tracking for active shipments, 50 waybills at a time';

    public function handle(ShipmentTrackingService $tracking): int
    {
        $flagged = $tracking->flagStale();
        $polled = $tracking->pollDue();
        $this->info("Flagged {$flagged} stale, polled {$polled} shipments.");

        return self::SUCCESS;
    }
}
