<?php

namespace App\Modules\Shipping\Models;

use App\Modules\Admin\Models\Admin;
use App\Modules\Order\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One admin-run Delhivery cost quote for an order and warehouse. Internal only: never touches the order total. */
class OrderShippingQuote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'branch', 'origin_pincode', 'destination_pincode', 'mode', 'payment_type', 'cod_amount',
        'weight_grams', 'length_cm', 'breadth_cm', 'height_cm', 'chargeable_grams', 'charged_weight_grams',
        'zone', 'gross_amount', 'total_amount', 'breakdown', 'admin_id',
    ];

    protected function casts(): array
    {
        return [
            'cod_amount' => 'decimal:2',
            'gross_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'breakdown' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
