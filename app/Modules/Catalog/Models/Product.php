<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Models\Concerns\HasCatalogOverride;
use App\Modules\Catalog\Models\Overrides\ProductOverride;
use App\Modules\Catalog\Support\CatalogVisibility;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'name',
    'slug',
    'hsncode',
    'group_id',
    'category_id',
    'brand_id',
    'thumbnail_img',
    'photos',
    'description',
    'tags',
    'published',
    'approved',
    'unit',
    'min_qty',
    'piece_per_carton',
    'warranty_months',
    'tax',
    'zoho_item_id',
    'synced_at',
])]
class Product extends Model
{
    use HasCatalogOverride;

    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $with = ['catalogOverride'];

    public static function catalogOverrideModel(): string
    {
        return ProductOverride::class;
    }

    protected function effectiveAttributeKeys(): array
    {
        return [
            'name', 'description', 'thumbnail_img', 'photos', 'tags', 'hsncode',
            'unit', 'min_qty', 'piece_per_carton', 'published',
        ];
    }

    protected function effectiveAttribute(string $key, mixed $b2b): mixed
    {
        if ($key === 'published') {
            // Admin can only hide (product, its category tree or its group).
            // Image-less products stay in stock and in admin, but not on the storefront.
            return (bool) $b2b && ! $this->hiddenOnStorefront() && $this->hasUsableImage();
        }

        return $this->overrideValue($key) ?? $b2b;
    }

    public function hiddenOnStorefront(): bool
    {
        $categoryId = $this->b2bValue('category_id');
        $groupId = $this->b2bValue('group_id');

        return $this->isHiddenByOverride()
            || CatalogVisibility::categoryHidden($categoryId === null ? null : (int) $categoryId)
            || CatalogVisibility::groupHidden($groupId === null ? null : (int) $groupId);
    }

    protected static function newFactory(): ProductFactory
    {
        return ProductFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'photos' => 'array',
            'published' => 'boolean',
            'approved' => 'boolean',
            'warranty_months' => 'integer',
            'tax' => 'decimal:2',
            'synced_at' => 'datetime',
        ];
    }

    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $query = static::query()->published();

        if ($field !== null) {
            return $query->where($field, $value)->first();
        }

        if (ctype_digit((string) $value)) {
            return $query->whereKey($value)->first();
        }

        return $query->where('slug', $value)->first();
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopePublished(Builder $query): Builder
    {
        $hiddenCategories = CatalogVisibility::hiddenCategoryIds();
        $hiddenGroups = CatalogVisibility::hiddenGroupIds();

        return $query->where($query->qualifyColumn('published'), true)
            ->where($query->qualifyColumn('approved'), true)
            ->whereDoesntHave('catalogOverride', fn (Builder $o) => $o->where('hidden', true))
            ->when($hiddenCategories !== [], fn (Builder $q) => $q->whereNotIn($q->qualifyColumn('category_id'), $hiddenCategories))
            ->when($hiddenGroups !== [], fn (Builder $q) => $q->whereNotIn($q->qualifyColumn('group_id'), $hiddenGroups))
            ->hasUsableImage();
    }

    /**
     * Effective thumbnail or any effective photo is a non-empty http(s) URL.
     * Reads go through overrides (admin can add or clear images).
     */
    public function hasUsableImage(): bool
    {
        if (self::isUsableImageUrl($this->thumbnail_img)) {
            return true;
        }

        foreach (is_array($this->photos) ? $this->photos : [] as $photo) {
            $url = is_array($photo) ? ($photo['file_name'] ?? $photo['url'] ?? $photo['path'] ?? null) : $photo;
            if (self::isUsableImageUrl($url)) {
                return true;
            }
        }

        return false;
    }

    public static function isUsableImageUrl(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);

        return $value !== ''
            && (str_starts_with(strtolower($value), 'https://')
                || str_starts_with(strtolower($value), 'http://'));
    }

    /**
     * SQL twin of hasUsableImage(): coalesce(override, B2B) for thumbnail_img and photos.
     * A non-null override wins, including an empty value that clears the B2B image.
     */
    public static function hasUsableImageSql(string $table = 'products'): string
    {
        $thumb = "coalesce((select po.thumbnail_img from product_overrides po where po.product_id = {$table}.id), {$table}.thumbnail_img)";
        $photos = "coalesce((select po.photos from product_overrides po where po.product_id = {$table}.id), {$table}.photos)";
        // Eloquent may store JSON with escaped slashes (https:\/\/); sync uses unescaped URLs.
        $photosUrl = "lower(replace({$photos}, '\\/', '/'))";

        return "(({$thumb} is not null and {$thumb} != '' and (lower({$thumb}) like 'https://%' or lower({$thumb}) like 'http://%'))"
            .' or ('
            ."{$photos} is not null and {$photos} != '' and {$photos} != '[]' and {$photos} != 'null'"
            ." and ({$photosUrl} like '%https://%' or {$photosUrl} like '%http://%')"
            .'))';
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeHasUsableImage(Builder $query): Builder
    {
        return $query->whereRaw(self::hasUsableImageSql($query->getModel()->getTable()));
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeWithoutUsableImage(Builder $query): Builder
    {
        return $query->whereRaw('not ('.self::hasUsableImageSql($query->getModel()->getTable()).')');
    }

    /**
     * @return BelongsTo<CategoryGroup, $this>
     */
    public function categoryGroup(): BelongsTo
    {
        return $this->belongsTo(CategoryGroup::class, 'group_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasOne<ProductVariant, $this>
     */
    public function defaultVariant(): HasOne
    {
        return $this->hasOne(ProductVariant::class)->where('is_default', true);
    }

    /**
     * @return HasMany<ProductTax, $this>
     */
    public function taxes(): HasMany
    {
        return $this->hasMany(ProductTax::class);
    }

    /**
     * @return list<array{name: string, values: list<string>}>
     */
    public function optionGroups(): array
    {
        $groups = [];

        foreach ($this->variants as $variant) {
            foreach ($variant->options ?? [] as $name => $value) {
                $groups[$name][] = (string) $value;
            }
        }

        return collect($groups)
            ->map(fn (array $values, string $name): array => [
                'name' => $name,
                'values' => array_values(array_unique($values)),
            ])
            ->values()
            ->all();
    }
}
