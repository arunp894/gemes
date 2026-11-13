<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Product;
use App\Models\PurchaseProduct;
use App\Models\Sale;
use App\Models\SalePayment;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * SaleImportService
 *
 * Parses an uploaded Excel/CSV, validates every row, groups lines into
 * orders, then delegates each order to SaleService::create() — the same
 * path as the manual terminal, so stock movements and payment status are
 * identical to a hand-entered sale.
 *
 * ── Row layout (columns A–P, rows 5+ in the template) ───────────────
 *   A  sale_date           required
 *   B  customer_name       required
 *   C  customer_email      optional – primary customer match key
 *   D  channel_code        required – must match Channel::code
 *   E  location_code       required – must match Location::location_code
 *   F  external_ref        optional – dedup key (eBay Sales Record #)
 *   G  external_order_id   optional
 *   H  shipping_charge     optional – summed across the rows of one sale
 *   I  note                optional
 *   J  payment_method      optional – defaults to bank_transfer
 *   K  sku                 required – Product::sku, or a purchase lot code (e.g. IM-007-022) to sell that exact piece
 *   L  qty                 required ≥ 1
 *   M  unit_price_inr      optional ≥ 0 – rate per CT (or per unit); leave blank when R has the total
 *   N  tax_percent         optional – defaults to 0
 *   O  discount_percent    optional – defaults to 0
 *   P  line_note           optional
 *   S  tax_amount_inr      optional ≥ 0 – the line's tax in INR; wins over tax_percent (N) when filled
 *   R  total_price_inr     optional ≥ 0 – the line's total price (before tax/discount). Give M or R; if both, R wins.
 *   Q  carat_weight (CT)   required for weighed gemstones, blank otherwise.
 *                          Total CT sold on this line (not per piece).
 *                          When filled, column M is the RATE PER CT and the
 *                          line total is CT x rate -- identical to the Sales
 *                          Terminal. When blank, total is qty x column M.
 *
 * ── Grouping ─────────────────────────────────────────────────────────
 *   Rows become a single Sale when they share:
 *     1. same channel_code + external_ref (if external_ref non-empty)
 *     2. same sale_date + customer_email  (if email present, no ext_ref)
 *     3. fallback: same sale_date + customer_name + channel + location -> one sale
 *
 * ── Stock flow ───────────────────────────────────────────────────────
 *   SaleService::create() is called with status=posted which triggers
 *   SaleService::post() → StockService::recordSalePosting().
 *   stock_movements OUT rows are written exactly as if the user had
 *   entered the sale at the terminal. If a product has insufficient
 *   stock the whole order is rejected (not just that line).
 *
 * ── Duplicate protection ─────────────────────────────────────────────
 *   (channel_id, external_ref) is a unique index on the sales table.
 *   Any group that would hit the index is skipped with a clear message.
 */
class SaleImportService
{
    /* ── column indices (0-based) ── */
    private const COL_DATE       = 0;
    private const COL_CUST_NAME  = 1;
    private const COL_CUST_EMAIL = 2;
    private const COL_CHANNEL    = 3;
    private const COL_LOCATION   = 4;
    private const COL_EXT_REF    = 5;
    private const COL_EXT_ORDER  = 6;
    private const COL_SHIPPING   = 7;
    private const COL_NOTE       = 8;
    private const COL_PAY_METHOD = 9;
    private const COL_SKU        = 10;
    private const COL_QTY        = 11;
    private const COL_PRICE      = 12;
    private const COL_TAX        = 13;
    private const COL_DISCOUNT   = 14;
    private const COL_LINE_NOTE  = 15;
    private const COL_CT         = 16;
    private const COL_TOTAL      = 17;
    private const COL_TAX_AMT    = 18;

    public function __construct(
        private SaleService  $saleService,
        private StockService $stock,
    ) {}

    /* ─────────────────────────────────────────────────────────────────
     |  PUBLIC: parse – dry-run, returns preview. Nothing persisted.
     | ─────────────────────────────────────────────────────────────────*/
    /**
     * @return array{groups: array, errors: array, summary: array}
     */
    public function parse(string $filePath): array
    {
        $rows   = $this->readFile($filePath);
        $groups = $this->groupRows($rows);

        $errors  = [];
        $preview = [];

        foreach ($groups as $key => $group) {
            $result = $this->validateGroup($group);
            if ($result['errors']) {
                $errors[$key] = $result['errors'];
            }
            $preview[$key] = $result['preview'];
        }

        return [
            'groups'  => $preview,
            'errors'  => $errors,
            'summary' => [
                'total_groups' => count($groups),
                'total_lines'  => array_sum(array_map('count', $groups)),
                'error_groups' => count($errors),
                'clean_groups' => count($groups) - count($errors),
            ],
        ];
    }

    /* ─────────────────────────────────────────────────────────────────
     |  PUBLIC: import – persist clean groups.
     |
     |  Each order is passed to SaleService::create() which owns its own
     |  DB::transaction(). We do NOT wrap it in another transaction here
     |  so a single failed order never rolls back the orders already
     |  imported before it.
     | ─────────────────────────────────────────────────────────────────*/
    /**
     * @return array{imported: int, skipped: int, duplicate: int, failed: int, errors: array, sale_ids: array}
     */
    public function import(string $filePath): array
    {
        $rows    = $this->readFile($filePath);
        $groups  = $this->groupRows($rows);
        $batchId = Str::uuid()->toString();

        $result = [
            'imported'  => 0,
            'skipped'   => 0,
            'duplicate' => 0,
            'failed'    => 0,
            'errors'    => [],
            'sale_ids'  => [],
        ];

        foreach ($groups as $key => $group) {
            $validated = $this->validateGroup($group);

            // ── Validation errors → skip ─────────────────────────────
            if ($validated['errors']) {
                $result['skipped']++;
                $result['errors'][$key] = $validated['errors'];
                continue;
            }

            $payload = $validated['payload'];

            // ── Duplicate guard (unique index: channel_id + external_ref) ─
            if (! empty($payload['external_ref']) && ! empty($payload['channel_id'])) {
                $exists = Sale::where('channel_id',   $payload['channel_id'])
                              ->where('external_ref', $payload['external_ref'])
                              ->withTrashed()
                              ->exists();
                if ($exists) {
                    $result['duplicate']++;
                    $result['errors'][$key] = [
                        "Duplicate: external_ref \"{$payload['external_ref']}\" already imported for this channel.",
                    ];
                    continue;
                }
            }

            // ── Persist via the normal sale flow ─────────────────────
            // SaleService::create() owns the transaction.  We stamp the
            // import columns (external_ref, batch_id) inside the payload
            // so they land atomically in the same transaction.
            try {
                $payload['import_batch_id'] = $batchId;

                $sale = $this->saleService->create($payload);

                $result['imported']++;
                $result['sale_ids'][] = $sale->id;
            } catch (Throwable $e) {
                $result['failed']++;
                $result['errors'][$key] = [$this->friendlyError($e->getMessage())];
            }
        }

        return $result;
    }

    /* ─────────────────────────────────────────────────────────────────
     |  PRIVATE: file reading
     | ─────────────────────────────────────────────────────────────────*/

    /**
     * Return rows as plain 0-indexed arrays (strings).
     * Skips header rows 1-4 and fully empty rows.
     */
    private function readFile(string $filePath): array
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if ($ext === 'csv') {
            return $this->readCsv($filePath);
        }

        $spreadsheet = IOFactory::load($filePath);
        $sheet       = $spreadsheet->getActiveSheet();
        $rows        = [];

        foreach ($sheet->getRowIterator(5) as $row) {
            $cells = [];
            foreach ($row->getCellIterator('A', 'S') as $cell) {
                $cells[] = trim((string) ($cell->getFormattedValue() ?? ''));
            }
            if (array_filter($cells) === []) {
                continue; // skip empty rows
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    private function readCsv(string $filePath): array
    {
        $rows   = [];
        $handle = fopen($filePath, 'r');
        $skip   = 0;

        while (($line = fgetcsv($handle)) !== false) {
            $skip++;
            if ($skip <= 4) {
                continue; // skip header rows
            }
            $cells = array_map('trim', $line);
            if (array_filter($cells) === []) {
                continue;
            }
            while (count($cells) < 19) {
                $cells[] = '';
            }
            $rows[] = $cells;
        }

        fclose($handle);
        return $rows;
    }

    /* ─────────────────────────────────────────────────────────────────
     |  PRIVATE: grouping
     | ─────────────────────────────────────────────────────────────────*/

    /**
     * Group rows into orders.
     * Priority: external_ref → date+email → date+customer name (same channel + location).
     * Rows with nothing else in common are never split: one customer on one day = one sale.
     */
    private function groupRows(array $rows): array
    {
        $groups = [];

        foreach ($rows as $rowIndex => $row) {
            $extRef  = trim($row[self::COL_EXT_REF]    ?? '');
            $date    = trim($row[self::COL_DATE]        ?? '');
            $email   = strtolower(trim($row[self::COL_CUST_EMAIL] ?? ''));
            $name    = strtolower(trim($row[self::COL_CUST_NAME]  ?? ''));
            $channel = strtolower(trim($row[self::COL_CHANNEL]    ?? ''));
            $loc     = strtolower(trim($row[self::COL_LOCATION]   ?? ''));

            if ($extRef !== '') {
                $key = "ext:{$channel}:{$extRef}";
            } elseif ($email !== '') {
                $key = "date_email:{$date}:{$email}:{$channel}";
            } else {
                $key = "date_name:{$date}:{$name}:{$channel}:{$loc}";
            }

            $groups[$key][] = array_merge($row, ['_row_index' => $rowIndex + 5]);
        }

        return $groups;
    }

    /* ─────────────────────────────────────────────────────────────────
     |  PRIVATE: validation + payload builder
     | ─────────────────────────────────────────────────────────────────*/

    /**
     * @return array{errors: array, preview: array, payload: array}
     */
    private function validateGroup(array $rows): array
    {
        $errors = [];
        $lines  = [];
        $first  = $rows[0];

        // ── Order-level fields (first row) ───────────────────────────
        $date         = trim($first[self::COL_DATE]       ?? '');
        $custName     = trim($first[self::COL_CUST_NAME]  ?? '');
        $custEmail    = trim($first[self::COL_CUST_EMAIL] ?? '');
        $channelCode  = strtolower(trim($first[self::COL_CHANNEL]   ?? ''));
        $locationCode = strtoupper(trim($first[self::COL_LOCATION]  ?? ''));
        $extRef       = trim($first[self::COL_EXT_REF]    ?? '');
        $extOrder     = trim($first[self::COL_EXT_ORDER]  ?? '');
        // One sale per group: shipping is the SUM over its rows, the note and payment method are the
        // first ones given. Line tax and discount are summed by SaleService from the lines themselves.
        $shipping     = round(array_sum(array_map(fn ($r) => (float) str_replace(',', '', $r[self::COL_SHIPPING] ?? '0'), $rows)), 2);
        $note         = collect($rows)->map(fn ($r) => trim($r[self::COL_NOTE] ?? ''))->filter()->unique()->implode(' | ');
        $payMethod    = strtolower(trim(collect($rows)->map(fn ($r) => trim($r[self::COL_PAY_METHOD] ?? ''))->first(fn ($v) => $v !== '') ?? '')) ?: 'bank_transfer';

        // Validate date
        if ($date === '' || strtotime($date) === false) {
            $errors[] = "Row {$first['_row_index']}: sale_date \"{$date}\" is not a valid date (use YYYY-MM-DD).";
        }

        // Validate customer name
        if ($custName === '') {
            $errors[] = "Row {$first['_row_index']}: customer_name is required.";
        }

        // Resolve channel
        $channel = null;
        if ($channelCode === '') {
            $errors[] = "Row {$first['_row_index']}: channel_code is required.";
        } else {
            $channel = Channel::where('code', $channelCode)->first();
            if (! $channel) {
                $errors[] = "Row {$first['_row_index']}: channel_code \"{$channelCode}\" not found in Paces. Valid: " . Channel::where('status', Channel::STATUS_ACTIVE)->orderBy('display_order')->pluck('code')->implode(', ') . '.';
            }
        }

        // Resolve location
        $location = null;
        if ($locationCode === '') {
            $errors[] = "Row {$first['_row_index']}: location_code is required.";
        } else {
            $location = Location::where('location_code', $locationCode)->first();
            if (! $location) {
                $errors[] = "Row {$first['_row_index']}: location_code \"{$locationCode}\" not found in Paces. Valid: " . Location::where('status', Location::STATUS_ACTIVE)->orderBy('location_code')->pluck('location_code')->implode(', ') . '.';
            }
        }

        // Validate payment method
        if (! array_key_exists($payMethod, SalePayment::METHODS)) {
            $errors[] = "Row {$first['_row_index']}: payment_method \"{$payMethod}\" is not valid. "
                      . 'Allowed: ' . implode(', ', array_keys(SalePayment::METHODS)) . '.';
            $payMethod = SalePayment::METHOD_BANK_TRANSFER;
        }

        // Resolve / auto-create customer
        $customer = null;
        if ($custName !== '') {
            $customer = $this->resolveCustomer($custName, $custEmail);
            if (! $customer) {
                $errors[] = "Row {$first['_row_index']}: could not resolve or create customer \"{$custName}\".";
            }
        }

        // ── Line-level fields ────────────────────────────────────────
        foreach ($rows as $row) {
            $rowNum   = $row['_row_index'];
            $sku      = trim($row[self::COL_SKU]        ?? '');
            $qty      = (int)   ($row[self::COL_QTY]    ?? 0);
            $priceRaw = str_replace(',', '', trim($row[self::COL_PRICE] ?? ''));
            $totalRaw = str_replace(',', '', trim($row[self::COL_TOTAL] ?? ''));
            $taxAmtRaw = str_replace(',', '', trim($row[self::COL_TAX_AMT] ?? ''));
            $price    = (float) $priceRaw;
            $taxPct   = (float) ($row[self::COL_TAX]      ?? 0);
            $discPct  = (float) ($row[self::COL_DISCOUNT] ?? 0);
            $lineNote = trim($row[self::COL_LINE_NOTE]  ?? '');
            $ctRaw    = str_replace(',', '', trim($row[self::COL_CT] ?? ''));

            if ($sku === '') {
                $errors[] = "Row {$rowNum}: sku is required.";
                continue;
            }

            // The sku column may hold a product SKU or a purchase lot code. A lot code
            // identifies one exact piece, so the line is pinned to it (no FIFO guess).
            $pp      = null;
            $product = Product::where('sku', $sku)->whereNull('deleted_at')->first();
            if (! $product) {
                $pp      = PurchaseProduct::where('lot_code', $sku)->whereNull('deleted_at')->first();
                $product = $pp?->resolved_product;
            }
            if (! $product) {
                $errors[] = "Row {$rowNum}: SKU or lot code \"{$sku}\" not found in Paces products.";
                continue;
            }

            if ($qty < 1) {
                $errors[] = "Row {$rowNum}: qty must be at least 1 (got {$qty}).";
                continue;
            }

            if ($priceRaw === '' && $totalRaw === '') {
                $errors[] = "Row {$rowNum}: enter unit_price_inr or total_price_inr.";
                continue;
            }
            if ($totalRaw !== '' && (! is_numeric($totalRaw) || (float) $totalRaw < 0)) {
                $errors[] = "Row {$rowNum}: total_price_inr \"{$totalRaw}\" must be a number of 0 or more.";
                continue;
            }
            if ($price < 0) {
                $errors[] = "Row {$rowNum}: unit_price_inr cannot be negative (got {$price}).";
                continue;
            }
            if ($taxAmtRaw !== '' && (! is_numeric($taxAmtRaw) || (float) $taxAmtRaw < 0)) {
                $errors[] = "Row {$rowNum}: tax_amount_inr \"{$taxAmtRaw}\" must be a number of 0 or more.";
                continue;
            }

            // ── CT (carat) — mirrors the Sales Terminal ──────────────────
            // A "weighed" product is one whose purchase piece carries a
            // carat_weight. Its CT is its own ledger, independent of qty,
            // so the seller must say how much CT this line consumes.
            // Without it the stock OUT books qty only and the CT ledger
            // (and sale_lines.carat_weight) silently never moves.
            $weighed = ($pp ?? $product->purchaseProduct)?->carat_weight !== null;
            $ct      = null;

            if ($ctRaw !== '') {
                if (! is_numeric($ctRaw) || (float) $ctRaw <= 0) {
                    $errors[] = "Row {$rowNum}: carat_weight \"{$ctRaw}\" must be a number greater than 0.";
                    continue;
                }
                if (! $weighed) {
                    $errors[] = "Row {$rowNum}: SKU \"{$sku}\" is not a weighed (CT) product — leave carat_weight blank.";
                    continue;
                }
                $ct = round((float) $ctRaw, 3);
            } elseif ($weighed) {
                $left = $pp ? $this->stock->remainingCaratForPieceGlobal($pp->id) : $this->stock->remainingCaratForProductGlobal($product->id);
                $errors[] = "Row {$rowNum}: carat_weight (CT) is required for SKU \"{$sku}\" (remaining {$left} ct).";
                continue;
            }

            // Weighed line: unit_price_inr is a per-ct rate and the line
            // total is CT x rate. SaleService totals qty x unit_price, so
            // send the per-piece equivalent (6dp, same as the terminal).
            // A total price (column R) wins over a rate: the line total is exactly that,
            // so the per-piece equivalent is total / qty.
            if ($totalRaw !== '') {
                $unitPrice = round((float) $totalRaw / $qty, 6);
            } else {
                $unitPrice = $ct !== null ? round($ct * $price / $qty, 6) : $price;
            }

            $lines[] = [
                'product_id'          => $product->id,
                'purchase_product_id' => $pp?->id,  // null = FIFO allocation in StockService
                'barcode'             => null,
                'qty'                 => $qty,
                'carat_weight'        => $ct,
                'unit_price'          => $unitPrice,
                'tax_percent'         => $taxPct,
                'tax_amount'          => $taxAmtRaw !== '' ? round((float) $taxAmtRaw, 2) : null,  // wins over tax_percent
                'discount_percent'    => $discPct,
                'notes'               => $lineNote ?: null,
            ];
        }

        // Aggregate CT per product across the order so two lines on the
        // same SKU can't together overdraw what the first one alone passed.
        $ctByProduct = [];
        $qtyByPiece = $ctByPiece = [];
        foreach ($lines as $l) {
            if ($l['purchase_product_id']) {
                $pid = $l['purchase_product_id'];
                $qtyByPiece[$pid] = ($qtyByPiece[$pid] ?? 0) + $l['qty'];
                $ctByPiece[$pid]  = ($ctByPiece[$pid] ?? 0) + (float) $l['carat_weight'];
                continue;
            }
            if ($l['carat_weight'] !== null) {
                $ctByProduct[$l['product_id']] = ($ctByProduct[$l['product_id']] ?? 0) + $l['carat_weight'];
            }
        }
        foreach ($ctByProduct as $productId => $needed) {
            $left = $this->stock->remainingCaratForProductGlobal((int) $productId);
            if ($left + 0.0005 < $needed) {
                $sku = Product::whereKey($productId)->value('sku');
                $errors[] = "SKU \"{$sku}\": insufficient CT — order needs {$needed} ct, remaining {$left} ct.";
            }
        }

        // Lines pinned to a lot code: the exact piece must cover the qty and CT.
        foreach ($qtyByPiece as $pid => $needQty) {
            $have = $this->stock->onHandForPieceGlobal((int) $pid);
            $lot  = PurchaseProduct::whereKey($pid)->value('lot_code');
            if ($have < $needQty) {
                $errors[] = "Lot \"{$lot}\": order needs {$needQty} pcs, only {$have} on hand.";
            }
            $leftCt = $this->stock->remainingCaratForPieceGlobal((int) $pid);
            if ($ctByPiece[$pid] > 0 && $leftCt + 0.0005 < $ctByPiece[$pid]) {
                $errors[] = "Lot \"{$lot}\": insufficient CT — order needs {$ctByPiece[$pid]} ct, remaining {$leftCt} ct.";
            }
        }

        if (empty($lines) && empty($errors)) {
            $errors[] = "Order has no valid product lines.";
        }

        // ── Build SaleService payload ─────────────────────────────────
        // external_ref and import_batch_id are included here so they land
        // inside the same DB::transaction() that SaleService owns — no
        // separate update() call needed after the fact.
        $payload = [];
        if (empty($errors)) {
            $saleDate = date('Y-m-d', strtotime($date));

            $payload = [
                'sale_date'         => $saleDate,
                'customer_id'       => $customer->id,
                'location_id'       => $location->id,
                'channel_id'        => $channel->id,
                'salesperson_id'    => null,
                'tax_type'          => Sale::TAX_NONE,
                'shipping_charge'   => $shipping,
                'note'              => $note ?: null,
                'status'            => Sale::STATUS_POSTED,
                'lines'             => $lines,
                'payments'          => [
                    [
                        'payment_date'     => $saleDate,
                        'amount'           => $this->calcGrandTotal($lines, $shipping),
                        'payment_method'   => $payMethod,
                        'reference_number' => $extRef ?: null,
                        'notes'            => null,
                    ],
                ],
                // import traceability — picked up by Sale::$fillable
                'external_ref'      => $extRef   ?: null,
                'external_order_id' => $extOrder ?: null,
                // import_batch_id is stamped by import() after this payload is built
            ];
        }

        // ── Preview data for the UI ───────────────────────────────────
        $preview = [
            'sale_date'      => $date,
            'customer_name'  => $custName,
            'customer_email' => $custEmail,
            'channel_code'   => $channelCode,
            'location_code'  => $locationCode,
            'external_ref'   => $extRef,
            'shipping'       => $shipping,
            'payment_method' => $payMethod,
            'line_count'     => count($rows),
            'lines'          => array_map(fn ($r) => [
                'sku'   => $r[self::COL_SKU]   ?? '',
                'qty'   => $r[self::COL_QTY]   ?? '',
                'price' => $r[self::COL_PRICE]  ?? '',
                'total' => $r[self::COL_TOTAL]  ?? '',
                'ct'    => $r[self::COL_CT]     ?? '',
            ], $rows),
            'has_errors'     => ! empty($errors),
        ];

        return compact('errors', 'preview', 'payload');
    }

    /* ─────────────────────────────────────────────────────────────────
     |  PRIVATE: customer resolution
     | ─────────────────────────────────────────────────────────────────*/

    /**
     * Match order: exact email → exact name (case-insensitive) → create walk-in.
     * Includes soft-deleted records on email match so a restored customer
     * isn't duplicated.
     */
    private function resolveCustomer(string $name, string $email): ?Customer
    {
        if ($email !== '') {
            $c = Customer::withTrashed()->where('email', $email)->first();
            if ($c) {
                return $c;
            }
        }

        $c = Customer::whereRaw('LOWER(name) = ?', [strtolower($name)])->first();
        if ($c) {
            return $c;
        }

        return Customer::create([
            'name'          => $name,
            'email'         => $email ?: null,
            'customer_type' => Customer::TYPE_WALKIN,
            'status'        => Customer::STATUS_ACTIVE,
            'notes'         => 'Auto-created during sale import.',
        ]);
    }

    /* ─────────────────────────────────────────────────────────────────
     |  PRIVATE: helpers
     | ─────────────────────────────────────────────────────────────────*/

    /**
     * Pre-calculate grand total, mirroring SaleService::recalculate(),
     * so the payment row amount matches the invoice total exactly.
     */
    private function calcGrandTotal(array $lines, float $shipping): float
    {
        $subtotal = 0.0;
        $tax      = 0.0;
        $discount = 0.0;

        foreach ($lines as $l) {
            $gross    = $l['qty'] * $l['unit_price'];
            $disc     = round($gross * ($l['discount_percent'] / 100), 2);
            $taxable  = $gross - $disc;
            $taxAmt   = isset($l['tax_amount']) ? (float) $l['tax_amount'] : round($taxable * ($l['tax_percent'] / 100), 2);
            $subtotal += $gross;
            $discount += $disc;
            $tax      += $taxAmt;
        }

        return round($subtotal - $discount + $tax + $shipping, 2);
    }

    /**
     * Strip internal class paths from exception messages before showing
     * them in the UI.  Keeps RuntimeException messages (stock errors)
     * readable while hiding stacktrace noise.
     */
    private function friendlyError(string $msg): string
    {
        // StockService throws: "Cannot post sale: Insufficient stock for..."
        // SaleService throws:  "Cannot post an empty sale."
        // Both are already human-readable; strip anything after a newline.
        return trim(explode("\n", $msg)[0]);
    }
}
