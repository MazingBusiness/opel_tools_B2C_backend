<?php

namespace App\Modules\Fulfilment\Services;

use App\Modules\Address\Models\Address;
use App\Modules\Address\Services\ZohoBooksContacts;
use App\Modules\Fulfilment\Models\Invoice;
use App\Modules\Fulfilment\Models\InvoiceItem;
use App\Modules\Fulfilment\Support\Branches;
use App\Modules\Fulfilment\Support\IndianState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Pushes an internal tax invoice to Zoho Books on demand (admin button).
 *
 * Duplicate protection:
 * - Claiming the invoice under lockForUpdate() + `pushing` status blocks concurrent double-clicks.
 * - `ignore_auto_number_generation=true` sends our own invoice number.
 * - After a timeout or 5xx (`needs_check`), the next attempt looks up the invoice number in Zoho
 *   before creating a new one.
 * - After every push/lookup, Zoho's returned total is compared with our grand_total; any diff
 *   marks `mismatch` so admin never silently accepts a different amount.
 */
class ZohoInvoiceService
{
    private const PUSHING_STALE_MINUTES = 2;

    public function __construct(private readonly ZohoBooksContacts $contacts) {}

    /** @return list<int> */
    public function activeTaxRates(): array
    {
        return array_values(array_map('intval', (array) config('zoho_books.active_tax_rates', [0, 5, 18, 28])));
    }

    public function taxIdFor(bool $intraState, ?float $rate): ?string
    {
        if ($rate === null) {
            return null;
        }
        $rounded = (int) round($rate);
        if (abs($rate - $rounded) > 0.001) {
            return null;
        }
        if (! in_array($rounded, $this->activeTaxRates(), true)) {
            return null;
        }
        $bucket = $intraState ? 'intra' : 'inter';
        $id = config("zoho_books.taxes.{$bucket}.{$rounded}");

        return filled($id) ? (string) $id : null;
    }

    /** @return list<int> invoice_item ids whose gst_rate is missing or inactive in Zoho */
    public function missingTaxItemIds(Invoice $invoice): array
    {
        $invoice->loadMissing('items');
        $missing = [];
        foreach ($invoice->items as $item) {
            $rate = $item->gst_rate === null ? null : (float) $item->gst_rate;
            if ($this->taxIdFor((bool) $invoice->intra_state, $rate) === null) {
                $missing[] = (int) $item->id;
            }
        }

        return $missing;
    }

    /** @return array<string, mixed> */
    public function metaFor(Invoice $invoice): array
    {
        $branch = Branches::all()[$invoice->branch] ?? null;

        return [
            'active_tax_rates' => $this->activeTaxRates(),
            'missing_tax_item_ids' => $this->missingTaxItemIds($invoice),
            'zoho_configured' => $this->contacts->invoicesEnabled(),
            'branch_location_configured' => filled($branch['zoho_location_id'] ?? null),
        ];
    }

    /**
     * @param  array<int, float|int|string>  $lineTaxes  map of invoice_item_id => active GST slab
     */
    public function push(int $invoiceId, array $lineTaxes = []): Invoice
    {
        [$invoice, $address, $locationId, $wasNeedsCheck] = DB::transaction(function () use ($invoiceId, $lineTaxes) {
            /** @var Invoice $invoice */
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
            $invoice->load(['items', 'challans.order']);

            if (filled($invoice->zoho_invoice_id)) {
                abort(Response::HTTP_CONFLICT, 'Invoice is already pushed to Zoho Books.');
            }
            $stalePushing = false;
            if ($invoice->zoho_status === Invoice::ZOHO_PUSHING) {
                $stalePushing = $invoice->updated_at !== null
                    && $invoice->updated_at->lte(now()->subMinutes(self::PUSHING_STALE_MINUTES));
                if (! $stalePushing) {
                    abort(Response::HTTP_CONFLICT, 'A Zoho push is already in progress for this invoice.');
                }
            }
            if (! $this->contacts->invoicesEnabled()) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Zoho Books is not connected yet.');
            }

            $branch = Branches::all()[$invoice->branch] ?? null;
            $locationId = (string) ($branch['zoho_location_id'] ?? '');
            if ($locationId === '') {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, "No Zoho location ID is configured for {$invoice->branch}.");
            }

            $expectedIntra = IndianState::same((string) ($branch['state'] ?? ''), (string) $invoice->billing_state);
            if ($expectedIntra !== (bool) $invoice->intra_state) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Invoice GST type does not match branch and shipping state.');
            }

            $order = $invoice->challans->first()?->order;
            $address = $order?->address_id ? Address::query()->find($order->address_id) : null;
            if (! $address) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Order has no linked shipping address to sync as a Zoho customer.');
            }

            if ($lineTaxes !== []) {
                $this->applyLineTaxes($invoice, $lineTaxes);
            }

            if ($this->missingTaxItemIds($invoice) !== []) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Select an active GST slab (0, 5, 18, or 28%) for every item before pushing to Zoho Books.');
            }

            $wasNeedsCheck = $invoice->zoho_status === Invoice::ZOHO_NEEDS_CHECK || $stalePushing;
            $invoice->update([
                'zoho_status' => Invoice::ZOHO_PUSHING,
                'zoho_last_error' => null,
                'zoho_attempts' => $invoice->zoho_attempts + 1,
            ]);

            return [$invoice->fresh(['items']), $address, $locationId, $wasNeedsCheck];
        });

        try {
            $contactId = $this->ensureContactId($address);
        } catch (Throwable $e) {
            return $this->recordFailure(
                $invoice,
                $wasNeedsCheck ? Invoice::ZOHO_NEEDS_CHECK : Invoice::ZOHO_FAILED,
                $e->getMessage(),
            );
        }

        if ($wasNeedsCheck) {
            try {
                $existing = $this->findByNumber($invoice->number);
            } catch (ConnectionException $e) {
                return $this->recordFailure($invoice, Invoice::ZOHO_NEEDS_CHECK, 'Zoho lookup timed out: '.$e->getMessage());
            } catch (Throwable $e) {
                return $this->recordFailure($invoice, Invoice::ZOHO_NEEDS_CHECK, $e->getMessage());
            }

            if ($existing !== null) {
                return $this->finalizeSuccess($invoice, $existing['invoice_id'], $existing['total']);
            }
        }

        $payload = $this->buildPayload($invoice, $contactId, $locationId);

        try {
            $url = $this->contacts->url('/invoices').'&ignore_auto_number_generation=true';
            $response = Http::withToken($this->contacts->accessToken(), 'Zoho-oauthtoken')
                ->timeout(25)
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            return $this->recordFailure($invoice, Invoice::ZOHO_NEEDS_CHECK, 'Zoho request timed out: '.$e->getMessage());
        } catch (Throwable $e) {
            return $this->recordFailure(
                $invoice,
                $wasNeedsCheck ? Invoice::ZOHO_NEEDS_CHECK : Invoice::ZOHO_FAILED,
                $e->getMessage(),
            );
        }

        if ($response->status() === 401) {
            $this->contacts->forgetAccessToken();
        }

        if ($response->serverError()) {
            return $this->recordFailure(
                $invoice,
                Invoice::ZOHO_NEEDS_CHECK,
                'Zoho Books returned HTTP '.$response->status().'. Check before retrying.',
            );
        }

        $zohoId = $response->json('invoice.invoice_id');
        if (! $response->successful() || (int) $response->json('code', -1) !== 0 || blank($zohoId)) {
            $msg = sprintf(
                'Zoho Books rejected invoice: HTTP %d, code %s, %s',
                $response->status(),
                (string) $response->json('code', '-'),
                (string) $response->json('message', 'no message'),
            );

            return $this->recordFailure($invoice, Invoice::ZOHO_FAILED, $msg);
        }

        $zohoTotal = $response->json('invoice.total');

        return $this->finalizeSuccess(
            $invoice,
            (string) $zohoId,
            is_numeric($zohoTotal) ? (float) $zohoTotal : null,
        );
    }

    /**
     * Recalculate updated line tax splits and invoice-level totals in one transaction,
     * keeping every line_total and grand_total unchanged (prices are GST-inclusive).
     *
     * @param  array<int, float|int|string>  $lineTaxes
     */
    private function applyLineTaxes(Invoice $invoice, array $lineTaxes): void
    {
        $active = $this->activeTaxRates();
        $itemsById = $invoice->items->keyBy('id');

        foreach ($lineTaxes as $itemId => $rawRate) {
            $id = (int) $itemId;
            if (! $itemsById->has($id)) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, "Invoice item {$id} does not belong to this invoice.");
            }
            if (! is_numeric($rawRate)) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Tax rate must be numeric.');
            }
            $rate = (float) $rawRate;
            $rounded = (int) round($rate);
            if (abs($rate - $rounded) > 0.001 || ! in_array($rounded, $active, true)) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, "GST rate {$rawRate}% is not an active Zoho Books slab.");
            }

            /** @var InvoiceItem $item */
            $item = $itemsById->get($id);
            $gross = (int) round((float) $item->line_total * 100);
            $taxable = (int) round($gross * 100 / (100 + $rounded));
            $tax = $gross - $taxable;
            $cgst = $invoice->intra_state ? intdiv($tax, 2) : 0;
            $sgst = $invoice->intra_state ? $tax - $cgst : 0;
            $igst = $invoice->intra_state ? 0 : $tax;

            $item->update([
                'gst_rate' => number_format((float) $rounded, 2, '.', ''),
                'taxable' => $taxable / 100,
                'cgst' => $cgst / 100,
                'sgst' => $sgst / 100,
                'igst' => $igst / 100,
            ]);
        }

        $invoice->load('items');
        $gross = 0;
        $taxable = 0;
        $cgst = 0;
        $sgst = 0;
        $igst = 0;
        foreach ($invoice->items as $item) {
            $gross += (int) round((float) $item->line_total * 100);
            $taxable += (int) round((float) $item->taxable * 100);
            $cgst += (int) round((float) $item->cgst * 100);
            $sgst += (int) round((float) $item->sgst * 100);
            $igst += (int) round((float) $item->igst * 100);
        }
        $roundOff = $gross - ($taxable + $cgst + $sgst + $igst);

        $invoice->update([
            'taxable_total' => $taxable / 100,
            'cgst_total' => $cgst / 100,
            'sgst_total' => $sgst / 100,
            'igst_total' => $igst / 100,
            'round_off' => $roundOff / 100,
        ]);
    }

    private function ensureContactId(Address $address): string
    {
        if (filled($address->zoho_contact_id)) {
            return (string) $address->zoho_contact_id;
        }
        if (! $this->contacts->enabled()) {
            throw new RuntimeException('Zoho Books contact sync is not configured (party_code_field missing).');
        }

        $contactId = $this->contacts->upsert($address);
        $address->forceFill([
            'zoho_contact_id' => $contactId,
            'zoho_synced_at' => now(),
        ])->save();

        return $contactId;
    }

    /** @return ?array{invoice_id: string, total: ?float} */
    private function findByNumber(string $number): ?array
    {
        $url = $this->contacts->url('/invoices').'&invoice_number='.urlencode($number);
        $response = Http::withToken($this->contacts->accessToken(), 'Zoho-oauthtoken')
            ->timeout(20)
            ->get($url);

        if ($response->status() === 401) {
            $this->contacts->forgetAccessToken();
        }
        if (! $response->successful() || (int) $response->json('code', -1) !== 0) {
            throw new RuntimeException('Zoho invoice lookup failed: HTTP '.$response->status().', '.(string) $response->json('message', 'no message'));
        }

        foreach ((array) $response->json('invoices', []) as $row) {
            if (($row['invoice_number'] ?? null) === $number && filled($row['invoice_id'] ?? null)) {
                return [
                    'invoice_id' => (string) $row['invoice_id'],
                    'total' => is_numeric($row['total'] ?? null) ? (float) $row['total'] : null,
                ];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function buildPayload(Invoice $invoice, string $contactId, string $locationId): array
    {
        $accountId = trim((string) config('zoho_books.account_id', ''));
        $lineItems = [];
        foreach ($invoice->items as $item) {
            $rate = (float) $item->gst_rate;
            $taxId = $this->taxIdFor((bool) $invoice->intra_state, $rate);
            if ($taxId === null) {
                throw new RuntimeException("No active Zoho tax ID for {$rate}% GST.");
            }

            $line = [
                'product_type' => 'goods',
                'name' => $item->title,
                'rate' => (float) $item->unit_price,
                'quantity' => (int) $item->qty,
                'unit' => 'pcs',
                'tax_id' => $taxId,
                'tax_percentage' => $rate,
            ];
            if (filled($item->zoho_item_id)) {
                $line['item_id'] = (string) $item->zoho_item_id;
            }
            if (filled($item->hsn)) {
                $line['hsn_or_sac'] = (string) $item->hsn;
            }
            if ($accountId !== '') {
                $line['account_id'] = $accountId;
            }
            $lineItems[] = $line;
        }

        return [
            'customer_id' => $contactId,
            'branch_id' => $locationId,
            'date' => ($invoice->created_at ?? now())->format('Y-m-d'),
            'invoice_number' => $invoice->number,
            'is_inclusive_tax' => true,
            'exchange_rate' => 1,
            'shipping_charge' => 0,
            'line_items' => $lineItems,
        ];
    }

    private function finalizeSuccess(Invoice $invoice, string $zohoId, ?float $zohoTotal): Invoice
    {
        $ourTotal = round((float) $invoice->grand_total, 2);
        $differs = $zohoTotal !== null && abs(round($zohoTotal, 2) - $ourTotal) >= 0.01;

        $invoice->update([
            'zoho_status' => $differs ? Invoice::ZOHO_MISMATCH : Invoice::ZOHO_SENT,
            'zoho_invoice_id' => $zohoId,
            'zoho_total' => $zohoTotal,
            'zoho_last_error' => $differs
                ? sprintf('Zoho total (%.2f) differs from invoice total (%.2f).', $zohoTotal, $ourTotal)
                : null,
            'zoho_pushed_at' => now(),
        ]);

        return $invoice->fresh();
    }

    private function recordFailure(Invoice $invoice, string $status, string $message): Invoice
    {
        $invoice->update([
            'zoho_status' => $status,
            'zoho_last_error' => mb_substr($message, 0, 1000),
        ]);

        return $invoice->fresh();
    }
}
