<?php

namespace App\Modules\Offer\Models;

use App\Modules\Catalog\Support\CatalogCache;
use App\Modules\Offer\Support\DiscountType;
use App\Modules\Offer\Support\OfferMath;
use App\Modules\Offer\Support\OfferState;
use App\Modules\Offer\Support\OfferStatus;
use App\Modules\Offer\Support\OfferType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property OfferType $type
 * @property OfferState $state
 * @property DiscountType $discount_type
 * @property string $discount_value
 * @property string|null $discount_cap
 * @property string $applies_to
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $ends_at
 * @property int $priority
 */
class Offer extends Model
{
    public const APPLIES_ALL = 'all';

    public const APPLIES_TARGETED = 'targeted';

    protected $fillable = [
        'name', 'type', 'state', 'discount_type', 'discount_value', 'discount_cap', 'applies_to',
        'min_order_value', 'min_quantity', 'new_customers_only', 'per_customer_limit', 'total_usage_limit',
        'starts_at', 'ends_at', 'priority', 'stackable', 'allow_below_b2b', 'badge_text', 'image_url', 'terms', 'version',
    ];

    protected $attributes = [
        'state' => 'draft',
        'applies_to' => self::APPLIES_TARGETED,
        'priority' => 0,
        'new_customers_only' => false,
        'stackable' => false,
        'allow_below_b2b' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => OfferType::class,
            'state' => OfferState::class,
            'discount_type' => DiscountType::class,
            'discount_value' => 'decimal:2',
            'discount_cap' => 'decimal:2',
            'min_order_value' => 'decimal:2',
            'new_customers_only' => 'boolean',
            'stackable' => 'boolean',
            'allow_below_b2b' => 'boolean',
            'min_quantity' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'priority' => 'integer',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Cached home / category payloads embed offer prices.
        static::saved(fn () => CatalogCache::bump());
        static::deleted(fn () => CatalogCache::bump());
    }

    /** @return HasMany<OfferTarget, $this> */
    public function targets(): HasMany
    {
        return $this->hasMany(OfferTarget::class);
    }

    /** @return HasMany<OfferAuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(OfferAuditLog::class);
    }

    /** Status shown to admins, from the admin state and the server clock. */
    public function statusAt(CarbonInterface $now): OfferStatus
    {
        return match ($this->state) {
            OfferState::Draft => OfferStatus::Draft,
            OfferState::Paused => OfferStatus::Paused,
            OfferState::Ended => OfferStatus::Ended,
            OfferState::Active => match (true) {
                $this->ends_at !== null && $this->ends_at->lte($now) => OfferStatus::Ended,
                $this->starts_at !== null && $this->starts_at->gt($now) => OfferStatus::Scheduled,
                default => OfferStatus::Live,
            },
        };
    }

    /**
     * Offers that set product prices right now: live, an active product-level type,
     * and, unless $withCartConditions (cart pricing), no cart conditions.
     * Keep in sync with OfferSql::eligibleWhere().
     *
     * @param  Builder<Offer>  $query
     * @return Builder<Offer>
     */
    public function scopePricingProducts(Builder $query, CarbonInterface $now, bool $withCartConditions = false): Builder
    {
        $at = $now->copy()->utc()->format('Y-m-d H:i:s');

        return $query
            ->where('state', OfferState::Active->value)
            ->whereIn('type', OfferType::productLevelActiveValues())
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->whereNull('min_order_value')
            ->when(! $withCartConditions, fn (Builder $q) => $q->whereNull('min_quantity')->where('new_customers_only', false))
            ->whereNull('per_customer_limit')
            ->whereNull('total_usage_limit');
    }

    /** Min-quantity or new-customer offers are priced in the cart only. Keep in sync with OfferSql. */
    public function hasCartConditions(): bool
    {
        return $this->min_quantity !== null || (bool) $this->new_customers_only;
    }

    /**
     * Discount in paise. $b2bCents is the raw B2B unit price; without allow_below_b2b the
     * result never goes below it. Null when the B2B price is unknown.
     */
    public function discountCents(int $baseCents, ?int $b2bCents = null): int
    {
        return OfferMath::discountCents(
            $baseCents,
            $this->discount_type,
            OfferMath::toCents((string) $this->discount_value),
            $this->discount_cap === null ? null : OfferMath::toCents((string) $this->discount_cap),
            $this->allow_below_b2b ? null : $b2bCents,
        );
    }
}
