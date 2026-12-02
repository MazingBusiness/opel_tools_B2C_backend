<?php

namespace App\Modules\Fulfilment\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Shipping\Models\Shipment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    public const ZOHO_PUSHING = 'pushing';

    public const ZOHO_SENT = 'sent';

    public const ZOHO_MISMATCH = 'mismatch';

    public const ZOHO_NEEDS_CHECK = 'needs_check';

    public const ZOHO_FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'intra_state' => 'boolean',
            'taxable_total' => 'decimal:2', 'cgst_total' => 'decimal:2', 'sgst_total' => 'decimal:2',
            'igst_total' => 'decimal:2', 'round_off' => 'decimal:2', 'grand_total' => 'decimal:2',
            'zoho_total' => 'decimal:2', 'zoho_attempts' => 'integer', 'zoho_pushed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function challans(): HasMany
    {
        return $this->hasMany(Challan::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }
}
