<?php

namespace App\Modules\Admin\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductVisibility;
use Illuminate\Database\Eloquent\Builder;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Admin product export: one row per product, storefront-effective values
 * (B2B + admin overrides), price and stock from the default variant.
 */
class ProductExport
{
    public const HEADERS = [
        'Product ID', 'Part No', 'Product Name', 'Brand', 'Category Group',
        'Category', 'Sub-category', 'Price (₹)', 'Stock', 'Visibility',
    ];

    /** Characters that make a CSV cell a formula in Excel / Sheets. */
    private const CSV_FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * @param  Builder<Product>  $query
     * @return string Temp file path; caller sends and deletes it.
     */
    public function write(Builder $query, string $format): string
    {
        $base = tempnam(sys_get_temp_dir(), 'opel-export-');
        @unlink($base);
        $path = $base.'.'.$format;
        $csv = $format === 'csv';
        $writer = $csv ? new CsvWriter : new XlsxWriter;
        $writer->openToFile($path);
        $failed = true;

        try {
            $writer->addRow(Row::fromValuesWithStyle(self::HEADERS, (new Style)->withFontBold(true)));

            $query->with([
                'brand', 'categoryGroup', 'category.parent', 'defaultVariant.catalogOverride',
            ])->lazyById(500, 'products.id', 'id')->each(function (Product $p) use ($writer, $csv): void {
                $writer->addRow(new Row(array_map(
                    fn (mixed $v): Cell => is_string($v) ? new StringCell($csv ? self::csvSafe($v) : $v) : Cell::fromValue($v),
                    $this->values($p),
                )));
            });
            $failed = false;
        } finally {
            $writer->close();
            if ($failed) {
                @unlink($path);
            }
        }

        return $path;
    }

    /**
     * Strings stay text (part numbers keep leading zeros, "=..." never becomes a
     * formula); price and stock are numbers so the sheet can sum them.
     *
     * @return list<int|float|string|null>
     */
    public function values(Product $p): array
    {
        $category = $p->category;
        $parent = $category?->parent;
        $variant = $p->defaultVariant;
        $price = $variant?->unit_price;

        return [
            (int) $p->id,
            $variant?->part_no === null ? null : (string) $variant->part_no,
            (string) $p->name,
            $p->brand?->name,
            $p->categoryGroup?->name,
            $parent ? $parent->name : $category?->name,
            $parent ? $category?->name : null,
            $price === null || $price === '' ? null : (float) $price,
            $variant ? $variant->effectiveStock() : null,
            ProductVisibility::of($p)->label(),
        ];
    }

    private static function csvSafe(string $value): string
    {
        return $value !== '' && in_array($value[0], self::CSV_FORMULA_PREFIXES, true) ? "'".$value : $value;
    }
}
