<?php

namespace App\Modules\Shipping\Models;

use App\Modules\Admin\Models\Admin;
use App\Modules\Fulfilment\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Delhivery forward shipment for one invoice (one box).
 *
 * pending → created | failed | needs_check;  needs_check → created | failed;  created → cancelled.
 * pending, needs_check and created hold the invoice's single active slot.
 */
class Shipment extends Model
{
    public const PENDING = 'pending';

    public const CREATED = 'created';

    public const NEEDS_CHECK = 'needs_check';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const ACTIVE = [self::PENDING, self::CREATED, self::NEEDS_CHECK];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cod_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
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
}
