<?php

namespace App\Modules\Offer\Models;

use App\Modules\Admin\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who changed which offer, and the old and new values. */
class OfferAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['offer_id', 'actor_id', 'action', 'changes'];

    protected function casts(): array
    {
        return ['changes' => 'array'];
    }

    /** @return BelongsTo<Admin, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'actor_id');
    }

    /** @param  array<string, mixed>|null  $changes */
    public static function record(Offer $offer, ?int $actorId, string $action, ?array $changes = null): void
    {
        static::query()->create([
            'offer_id' => $offer->id,
            'actor_id' => $actorId,
            'action' => $action,
            'changes' => $changes,
        ]);
    }
}
