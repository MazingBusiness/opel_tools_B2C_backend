<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CategoryGroup;
use App\Modules\Catalog\Models\Product;
use App\Modules\Offer\Models\Offer;
use App\Modules\Offer\Support\DiscountType;
use App\Modules\Offer\Support\OfferType;
use App\Modules\Offer\Support\TargetType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One offer as the editor sends it: the whole record plus its targets.
 * Only product-level types can be saved. Min-quantity and new-customer conditions
 * are priced in the cart; other conditions are refused for now.
 */
class SaveAdminOfferRequest extends FormRequest
{
    public const BADGE_MAX = 12;

    public const CONDITION_FIELDS = ['min_order_value', 'per_customer_limit', 'total_usage_limit'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $percentage = $this->input('discount_type') === DiscountType::Percentage->value;

        return [
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', Rule::in(OfferType::productLevelActiveValues())],
            'discount_type' => ['required', Rule::enum(DiscountType::class)],
            'discount_value' => ['required', 'numeric', 'min:0.01', $percentage ? 'max:100' : 'max:9999999'],
            'discount_cap' => array_values(array_filter(['nullable', $percentage ? null : 'prohibited', 'numeric', 'min:0.01', 'max:9999999'])),
            'applies_to' => ['required', Rule::in([Offer::APPLIES_ALL, Offer::APPLIES_TARGETED])],
            'targets' => ['present', 'array', 'max:500'],
            'targets.*.target_type' => ['required', Rule::enum(TargetType::class)],
            'targets.*.target_id' => ['required', 'integer', 'min:1'],
            'targets.*.excluded' => ['boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => array_values(array_filter(['nullable', 'date', $this->filled('starts_at') ? 'after:starts_at' : null])),
            'priority' => ['integer', 'min:-1000', 'max:1000'],
            'min_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'new_customers_only' => ['boolean'],
            'allow_below_b2b' => ['boolean'],
            'badge_text' => ['nullable', 'string', 'max:'.self::BADGE_MAX],
            'image_url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'terms' => ['nullable', 'string', 'max:5000'],
            ...array_fill_keys(self::CONDITION_FIELDS, ['prohibited']),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'type.in' => 'Only Product Discount and Category / Brand Sale offers can be saved for now.',
            'ends_at.after' => 'The end must be after the start.',
            ...array_fill_keys(array_map(fn (string $f): string => "{$f}.prohibited", self::CONDITION_FIELDS),
                'Offer conditions are not available yet.'),
        ];
    }

    public function after(): array
    {
        return [fn (Validator $v) => $this->checkTargets($v)];
    }

    private function checkTargets(Validator $v): void
    {
        if ($v->errors()->isNotEmpty()) {
            return;
        }
        $targets = collect($this->input('targets', []));
        $included = $targets->reject(fn (array $t): bool => (bool) ($t['excluded'] ?? false));

        if ($this->input('applies_to') === Offer::APPLIES_TARGETED && $included->isEmpty()) {
            $v->errors()->add('targets', 'Pick at least one product, category, group or brand.');
        }
        if ($this->input('applies_to') === Offer::APPLIES_ALL && $included->isNotEmpty()) {
            $v->errors()->add('targets', 'An all-products offer can only have exclusions.');
        }
        if ($this->input('discount_type') === DiscountType::SpecialPrice->value
            && ($this->input('applies_to') !== Offer::APPLIES_TARGETED
                || $included->contains(fn (array $t): bool => $t['target_type'] !== TargetType::Product->value))) {
            $v->errors()->add('discount_type', 'A special price can only apply to selected products.');
        }

        $keys = $targets->map(fn (array $t): string => $t['target_type'].':'.$t['target_id']);
        if ($keys->duplicates()->isNotEmpty()) {
            $v->errors()->add('targets', 'Each product, category, group or brand can appear only once.');
        }

        $models = [
            TargetType::Product->value => Product::class,
            TargetType::Category->value => Category::class,
            TargetType::Group->value => CategoryGroup::class,
            TargetType::Brand->value => Brand::class,
        ];
        foreach ($targets->groupBy('target_type') as $type => $rows) {
            $ids = $rows->pluck('target_id')->map(fn ($id): int => (int) $id)->unique();
            $found = $models[$type]::query()->whereIn('id', $ids)->count();
            if ($found !== $ids->count()) {
                $v->errors()->add('targets', "Some selected {$type} targets no longer exist.");
            }
        }
    }

    /** @return array<string, mixed> offer columns, dates in UTC */
    public function offerAttributes(): array
    {
        $d = $this->validated();
        // Admins work in IST; a time sent without an offset is read as IST, not the app's UTC.
        $utc = fn (?string $at): ?string => $at === null ? null : Carbon::parse($at, 'Asia/Kolkata')->utc()->format('Y-m-d H:i:s');
        $percentage = $d['discount_type'] === DiscountType::Percentage->value;

        return [
            'name' => trim($d['name']),
            'type' => $d['type'],
            'discount_type' => $d['discount_type'],
            'discount_value' => $d['discount_value'],
            'discount_cap' => $percentage ? ($d['discount_cap'] ?? null) : null,
            'applies_to' => $d['applies_to'],
            'starts_at' => $utc($d['starts_at'] ?? null),
            'ends_at' => $utc($d['ends_at'] ?? null),
            'priority' => (int) ($d['priority'] ?? 0),
            'min_quantity' => ($d['min_quantity'] ?? null) === null ? null : (int) $d['min_quantity'],
            'new_customers_only' => (bool) ($d['new_customers_only'] ?? false),
            'allow_below_b2b' => (bool) ($d['allow_below_b2b'] ?? false),
            'badge_text' => filled($d['badge_text'] ?? null) ? trim($d['badge_text']) : null,
            'image_url' => filled($d['image_url'] ?? null) ? $d['image_url'] : null,
            'terms' => filled($d['terms'] ?? null) ? $d['terms'] : null,
        ];
    }

    /** @return list<array{target_type: string, target_id: int, excluded: bool}> */
    public function targetRows(): array
    {
        return array_values(array_map(fn (array $t): array => [
            'target_type' => $t['target_type'],
            'target_id' => (int) $t['target_id'],
            'excluded' => (bool) ($t['excluded'] ?? false),
        ], $this->validated('targets') ?? []));
    }
}
