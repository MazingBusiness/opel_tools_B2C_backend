<?php

namespace App\Modules\Offer\Models;

use App\Modules\Offer\Support\TargetType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property TargetType $target_type
 * @property int $target_id
 * @property bool $excluded
 */
class OfferTarget extends Model
{
    public $timestamps = false;

    protected $fillable = ['offer_id', 'target_type', 'target_id', 'excluded'];

    protected function casts(): array
    {
        return [
            'target_type' => TargetType::class,
            'target_id' => 'integer',
            'excluded' => 'boolean',
        ];
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
