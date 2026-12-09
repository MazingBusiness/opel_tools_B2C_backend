<?php

namespace App\Modules\Admin\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Services\CatalogOverrideService;
use App\Modules\Catalog\Support\CatalogCache;
use App\Modules\Catalog\Support\CatalogVisibility;
use App\Modules\Catalog\Support\PartNumber;
use App\Modules\Catalog\Support\ProductVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Re-import of the product export: only the Visibility column is read, matched
 * by Part No. Admin controls one thing, the product's own hidden flag:
 *  - Hidden / Hide / Hidden (admin) → set the admin hide (if not already set).
 *  - Visible / Show → clear the admin hide, only when the product is admin-hidden;
 *    otherwise ignored (hidden for a reason admin can't change here).
 *  - Hidden via parent / No image / Off in B2B → system labels, never acted on.
 * Stateless: preview and apply both recompute from the file and the current DB.
 */
class ProductVisibilityImport
{
    public const MAX_ROWS = 20000;

    private const HIDE = ['hidden', 'hide', 'hidden (admin)'];

    private const SHOW = ['visible', 'show'];

    /** Shown in the preview; counts always cover every row. */
    private const MAX_LISTED = 500;

    public function __construct(private CatalogOverrideService $overrides) {}

    /**
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>, truncated: bool, plan: list<array{id: int, hidden: bool|null, version: int}>}
     */
    public function plan(string $path, string $extension): array
    {
        $rows = $this->read($path, $extension);

        $wanted = array_values(array_unique(array_filter(array_map(fn (array $r) => $r['key'], $rows))));
        $products = [];
        foreach (array_chunk($wanted, 1000) as $chunk) {
            ProductVariant::query()->whereIn('part_no_normalized', $chunk)
                ->with('product.catalogOverride')
                ->get()
                ->each(function (ProductVariant $v) use (&$products): void {
                    if ($v->product) {
                        $products[$v->part_no_normalized] = $v->product;
                    }
                });
        }

        $seen = [];
        $seenProducts = [];
        $summary = ['rows' => count($rows), 'hide' => 0, 'unhide' => 0, 'unchanged' => 0, 'ignored' => 0, 'errors' => 0];
        $listed = [];
        $plan = [];

        foreach ($rows as $r) {
            [$status, $message, $product] = $this->decide($r, $products, $seen, $seenProducts);
            $summary[$status === 'error' ? 'errors' : $status]++;

            if ($product && ($status === 'hide' || $status === 'unhide')) {
                $plan[] = ['id' => (int) $product->id, 'hidden' => $status === 'hide' ? true : null, 'version' => $this->overrides->version($product)];
            }
            if ($status !== 'unchanged') {
                $listed[] = [
                    'line' => $r['line'],
                    'part_no' => $r['part_no'],
                    'value' => $r['value'],
                    'status' => $status,
                    'product_id' => $product ? (int) $product->id : null,
                    'name' => $product?->name,
                    'current' => $product ? ProductVisibility::of($product)->label() : null,
                    'message' => $message,
                ];
            }
        }

        usort($listed, fn ($a, $b) => [$a['status'] !== 'error', $a['line']] <=> [$b['status'] !== 'error', $b['line']]);

        return [
            'summary' => $summary,
            'rows' => array_slice($listed, 0, self::MAX_LISTED),
            'truncated' => count($listed) > self::MAX_LISTED,
            'plan' => $plan,
        ];
    }

    /**
     * Writes every change in one transaction, each guarded by the override
     * version plan() saw. Anything changed since then rolls the import back.
     *
     * @param  list<array{id: int, hidden: bool|null, version: int}>  $plan
     */
    public function apply(array $plan, ?int $userId): void
    {
        DB::transaction(function () use ($plan, $userId): void {
            foreach ($plan as $change) {
                $ok = $this->overrides->write('products', $change['id'], $change['version'], ['hidden' => $change['hidden']], $userId, bumpCache: false);
                if (! $ok) {
                    throw new ImportConflictException;
                }
            }
        });
        CatalogCache::bump();
    }

    /**
     * @param  array{line: int, part_no: string, key: string, value: string}  $r
     * @param  array<string, Product>  $products
     * @param  array<string, int>  $seen
     * @param  array<int, int>  $seenProducts
     * @return array{0: string, 1: string|null, 2: Product|null}
     */
    private function decide(array $r, array $products, array &$seen, array &$seenProducts): array
    {
        if ($r['key'] === '') {
            return ['error', 'Part No is empty.', null];
        }
        if (isset($seen[$r['key']])) {
            return ['error', "Part No repeats row {$seen[$r['key']]}.", null];
        }
        $seen[$r['key']] = $r['line'];

        $product = $products[$r['key']] ?? null;
        if (! $product) {
            return ['error', 'Unknown part number.', null];
        }
        if (isset($seenProducts[$product->id])) {
            return ['error', "Same product as row {$seenProducts[$product->id]}.", $product];
        }
        $seenProducts[$product->id] = $r['line'];

        $value = mb_strtolower(trim($r['value']));
        $passive = array_map(fn (ProductVisibility $v) => mb_strtolower($v->label()), [
            ProductVisibility::HiddenViaParent, ProductVisibility::NoImage, ProductVisibility::OffInB2b,
        ]);
        $adminHidden = $product->isHiddenByOverride();

        if (in_array($value, self::HIDE, true)) {
            return $adminHidden ? ['unchanged', null, $product] : ['hide', null, $product];
        }
        if (in_array($value, self::SHOW, true)) {
            if ($adminHidden) {
                $after = $this->reasonWithoutAdminHide($product);

                return ['unhide', $after ? "Admin hide removed, but still not visible: {$after}." : null, $product];
            }
            $current = ProductVisibility::of($product);

            return $current === ProductVisibility::Visible
                ? ['unchanged', null, $product]
                : ['ignored', "Not admin-hidden ({$current->label()}); import can't change that.", $product];
        }
        if (in_array($value, $passive, true)) {
            $current = ProductVisibility::of($product);

            return mb_strtolower($current->label()) === $value
                ? ['unchanged', null, $product]
                : ['ignored', "Sheet says \"{$r['value']}\" but it is {$current->label()}; only Visible or Hidden change anything.", $product];
        }

        return ['error', $value === ''
            ? 'Visibility is empty.'
            : 'Unknown value. Use Visible, Show, Hidden or Hide.', $product];
    }

    private function reasonWithoutAdminHide(Product $p): ?string
    {
        return match (true) {
            CatalogVisibility::categoryHidden((int) $p->category_id) || CatalogVisibility::groupHidden((int) $p->group_id) => ProductVisibility::HiddenViaParent->label(),
            ! $p->hasUsableImage() => ProductVisibility::NoImage->label(),
            ! ((bool) $p->b2bValue('published') && (bool) $p->approved) => ProductVisibility::OffInB2b->label(),
            default => null,
        };
    }

    /**
     * @return list<array{line: int, part_no: string, key: string, value: string}>
     */
    private function read(string $path, string $extension): array
    {
        $reader = $extension === 'csv' ? new CsvReader : new XlsxReader;
        $reader->open($path);
        $rows = [];
        $partCol = $visCol = null;

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $line = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $line++;
                    $cells = array_map(fn ($v) => self::text($v), $row->toArray());
                    if ($partCol === null) {
                        $headers = array_map(fn (string $h) => mb_strtolower(trim(ltrim($h, "\u{FEFF}"))), $cells);
                        $partCol = array_search('part no', $headers, true);
                        $visCol = array_search('visibility', $headers, true);
                        if ($partCol === false || $visCol === false) {
                            throw ValidationException::withMessages([
                                'file' => 'The first row must have "Part No" and "Visibility" columns (use the exported sheet).',
                            ]);
                        }

                        continue;
                    }
                    if (implode('', $cells) === '') {
                        continue;
                    }
                    if (count($rows) >= self::MAX_ROWS) {
                        throw ValidationException::withMessages(['file' => 'Too many rows (max '.self::MAX_ROWS.').']);
                    }
                    $part = $cells[$partCol] ?? '';
                    $rows[] = [
                        'line' => $line,
                        'part_no' => $part,
                        'key' => $part === '' ? '' : PartNumber::normalize($part),
                        'value' => $cells[$visCol] ?? '',
                    ];
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }

        if ($partCol === null) {
            throw ValidationException::withMessages(['file' => 'The file is empty.']);
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'No product rows found under the header.']);
        }

        return $rows;
    }

    /** Cell → trimmed text; drops the CSV formula guard (') the export adds. */
    private static function text(mixed $v): string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_float($v) && floor($v) === $v) {
            $v = (int) $v;
        }
        $s = trim((string) $v);

        return str_starts_with($s, "'") ? substr($s, 1) : $s;
    }
}
