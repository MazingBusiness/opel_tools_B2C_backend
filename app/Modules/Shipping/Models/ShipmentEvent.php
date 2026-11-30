<?php

namespace App\Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShipmentEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** Stable unique key for one Delhivery scan, as required: hash of scan+type+time+location. */
    public static function hash(string $scan, string $type, string $time, string $location): string
    {
        return hash('sha256', $scan."\n".$type."\n".$time."\n".$location);
    }
}
