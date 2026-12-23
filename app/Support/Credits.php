<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Customer;
use App\Models\CustomerCreditAccount;
use App\Models\FiscalDocumentIntent;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\TenantSetting;
use App\Services\Credits\CreditReservationFiscalHoldService;
use App\Support\Inventory\ProductQuantityPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Credits
{
    public static function enabled(?int $businessId = null): bool
    {
        return self::salesEnabled($businessId);
    }

    public static function salesEnabled(?int $businessId = null): bool
    {
        $businessId ??= currentBusinessId();

        if (! $businessId || ! module_enabled('credits', $businessId)) {
            return false;
        }

        return (bool) TenantSetting::query()
            ->where('business_id', $businessId)
            ->value('enable_credit_sales');
    }

    public static function collectionsAvailable(int $businessId): bool
    {
        return module_enabled('credits', $businessId) && (
            self::salesEnabled($businessId)
            || CustomerCreditAccount::query()->where('business_id', $businessId)->where('current_balance', '>', 0)->exists()
        );
    }

    public static function isEligibleRouteSaleCustomer(?Customer $customer): bool
    {
        $number = strtoupper((string) preg_replace('/[\s-]+/', '', trim((string) $customer?->doc_number)));

        return strtoupper(trim((string) $customer?->doc_type)) === 'NIT' && $number !== '' && $number !== 'CF';
    }

    public static function reservationsEnabled(?int $businessId = null): bool
    {
        $businessId ??= currentBusinessId();

        return $businessId && self::enabledReservationSettings($businessId)->exists();
    }

    public static function reserveStockOnCreditReservations(?int $businessId = null): bool
    {
        $businessId ??= currentBusinessId();

        if (! $businessId) {
            return true;
        }

        $settings = self::enabledReservationSettings($businessId)->first(['reserve_stock_on_credit_reservations']);

        return $settings !== null && ($settings->reserve_stock_on_credit_reservations ?? true);
    }

    private static function enabledReservationSettings(int $businessId): Builder
    {
        // The request-level module cache can predate a concurrent settings update.
        return TenantSetting::query()
            ->where('business_id', $businessId)
            ->where('enable_credit_reservations', true)
            ->whereExists(fn ($modules) => $modules->from('tenant_modules')
                ->whereColumn('tenant_modules.business_id', 'tenant_settings.business_id')
                ->where('module', 'credits')
                ->where('is_enabled', true));
    }

    /** Acquire before inventory locks and consistent reads in a stock transaction. */
    public static function lockInventoryConfiguration(int $businessId, bool $creditMutation = false): void
    {
        // SuperAdmin takes the exclusive business lock. Independent stock writes
        // can share it. Credit writers also serialize receipt/line mutations.
        Business::query()->whereKey($businessId)->sharedLock()->firstOrFail(['id']);

        if ($creditMutation) {
            self::lockReservationMutation($businessId);
        }
    }

    /** The caller already holds the shared business lock. */
    public static function lockReservationMutation(int $businessId): void
    {
        TenantSetting::query()->where('business_id', $businessId)->lockForUpdate()->first(['id']);
    }

    /** Match completed allocations and any linked fiscal finalization that can still create them. */
    public static function lockSaleInventoryConfiguration(int $businessId, int $saleId): void
    {
        self::lockInventoryConfiguration($businessId);

        // Read the intent first. If it becomes finalized between these reads,
        // its committed allocations are visible to the second read.
        $intent = FiscalDocumentIntent::query()->where('business_id', $businessId)
            ->where('finalized_sale_id', $saleId)->first(['operation_type', 'operation_payload', 'status']);
        $canAllocate = $intent?->isUnresolved()
            && CreditReservationFiscalHoldService::canWriteAllocations($intent->operation_type, $intent->operation_payload);

        if ($canAllocate || CreditReceiptLineInvoice::query()->where('business_id', $businessId)
            ->where('sale_id', $saleId)->whereNull('reversed_at')->exists()) {
            self::lockReservationMutation($businessId);
        }
    }

    /** The caller owns the settings transaction and the exclusive business lock. */
    public static function restoreReservationStock(int $businessId, bool $allowNegativeStock): void
    {
        app(CreditReservationFiscalHoldService::class)->moveOverlappingStockToCreditReservations($businessId);
        $lines = CreditReceiptLine::query()->openForStockReservation($businessId);

        if (! $allowNegativeStock) {
            $requests = (clone $lines)
                ->selectRaw('branch_id, product_id, SUM(qty_pending) as requested')
                ->groupBy('branch_id', 'product_id')
                ->orderBy('branch_id')
                ->orderBy('product_id')
                ->get();
            $productNames = Product::query()->where('business_id', $businessId)
                ->whereIn('id', $requests->pluck('product_id')->unique())->pluck('name', 'id');
            $branchNames = Branch::query()->where('business_id', $businessId)
                ->whereIn('id', $requests->pluck('branch_id')->unique())->pluck('name', 'id');
            $deficits = [];

            foreach ($requests->groupBy('branch_id') as $branchId => $branchRequests) {
                $stock = StockAvailability::getBreakdownForProducts($businessId, (int) $branchId, $branchRequests->pluck('product_id')->all());

                foreach ($branchRequests as $request) {
                    $productId = $request->product_id;
                    $breakdown = $stock->get($productId);
                    $available = ProductQuantityPolicy::subtract($breakdown['physical_stock'], ProductQuantityPolicy::add(
                        $breakdown['reserved_pre_sales'], $breakdown['reserved_other'],
                    ));
                    $missing = bcsub((string) $request->requested, $available, ProductQuantityPolicy::SCALE);

                    if (ProductQuantityPolicy::compare($missing, '0') > 0) {
                        $deficits[] = "{$branchNames[$branchId]} · {$productNames[$productId]} (#{$productId}): faltan {$missing} unidades.";
                    }
                }
            }

            if ($deficits !== []) {
                throw ValidationException::withMessages([
                    'reserve_stock_on_credit_reservations' => 'Stock insuficiente para reservar las cantidades pendientes. '.implode(' ', $deficits),
                ]);
            }
        }

        $lines->whereColumn('qty_reserved', '<>', 'qty_pending')->update(['qty_reserved' => DB::raw('qty_pending')]);
    }

    /** An active FEL intent may rely on stock held by its credit reservation. */
    public static function assertReservationStockCanBeReleased(int $businessId): void
    {
        $linesByBranch = CreditReceiptLine::query()->openForStockReservation($businessId)
            ->where('qty_reserved', '>', 0)
            ->get(['id', 'branch_id'])
            ->groupBy('branch_id');

        foreach ($linesByBranch as $branchId => $lines) {
            app(CreditReservationFiscalHoldService::class)->assertAvailable(
                $businessId,
                (int) $branchId,
                $lines->map(fn (CreditReceiptLine $line): array => ['credit_line_id' => $line->id])->all(),
                errorKey: 'reserve_stock_on_credit_reservations',
            );
        }
    }

    public static function releaseReservationStock(int $businessId): void
    {
        CreditReceiptLine::query()
            ->where('business_id', $businessId)
            ->whereIn('status', ['pending', 'partially_invoiced'])
            ->where('qty_reserved', '>', 0)
            ->update(['qty_reserved' => 0]);

        StockReservation::query()
            ->where('business_id', $businessId)
            ->where('source_type', 'credit_receipt')
            ->where('status', 'active')
            ->update([
                'status' => 'released',
                'released_at' => now(),
            ]);
    }

    public static function formatNumber(CreditReceipt|int|null $receipt): string
    {
        $number = $receipt instanceof CreditReceipt ? $receipt->receipt_number : $receipt;

        return 'CR-'.($number ?: '0');
    }

    public static function formatReceiptBalance(?string $amount, string $country): string
    {
        if ($amount === null) {
            return '—';
        }

        [$whole, $cents] = explode('.', bcadd($amount, '0', 2));
        $formatted = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', ',', $whole).'.'.$cents;
        $currency = Currency::forCountry($country);
        $symbol = $currency['symbol'] ?? 'Q';

        return ($currency['position'] ?? 'before') === 'after'
            ? "{$formatted} {$symbol}"
            : "{$symbol} {$formatted}";
    }

    public static function refreshLine(CreditReceiptLine $line): CreditReceiptLine
    {
        $pending = bcsub(
            bcsub((string) $line->quantity, (string) $line->qty_invoiced, ProductQuantityPolicy::SCALE),
            (string) $line->qty_cancelled,
            ProductQuantityPolicy::SCALE,
        );
        $pending = bccomp($pending, '0', ProductQuantityPolicy::SCALE) < 0 ? '0' : $pending;
        $pendingTotal = self::roundMoney(bcmul((string) $line->unit_price, $pending, 8));
        $status = match (true) {
            bccomp($pending, '0', ProductQuantityPolicy::SCALE) === 0
                && bccomp((string) $line->qty_invoiced, '0', ProductQuantityPolicy::SCALE) > 0 => 'invoiced',
            bccomp($pending, '0', ProductQuantityPolicy::SCALE) === 0 => 'cancelled',
            bccomp((string) $line->qty_invoiced, '0', ProductQuantityPolicy::SCALE) > 0 => 'partially_invoiced',
            default => 'pending',
        };

        $line->update([
            'qty_reserved' => ProductQuantityPolicy::minimum($line->qty_reserved, $pending),
            'qty_pending' => $pending,
            'pending_total' => $pendingTotal,
            'status' => $status,
        ]);

        return $line->refresh();
    }

    public static function refreshReceipt(CreditReceipt $receipt): CreditReceipt
    {
        $receipt->loadMissing('lines');
        $pendingTotal = $receipt->lines()
            ->pluck('pending_total')
            ->reduce(fn (string $total, $amount): string => bcadd($total, (string) $amount, 2), '0');
        $hasPending = $receipt->lines()->where('qty_pending', '>', 0)->exists();
        $hasInvoiced = $receipt->lines()->where('qty_invoiced', '>', 0)->exists();
        $hasActiveLines = $receipt->lines()->where('status', '!=', 'cancelled')->exists();

        $status = match (true) {
            ! $hasActiveLines => 'cancelled',
            ! $hasPending => 'invoiced',
            $hasInvoiced => 'partially_invoiced',
            default => 'pending',
        };

        $receipt->update([
            'pending_total' => $pendingTotal,
            'status' => $status,
        ]);

        return $receipt->refresh();
    }

    /**
     * The caller owns the transaction and the configuration and Sale locks.
     * Reversal rows remain as audit evidence. The marker makes retries idempotent.
     */
    public static function restoreSaleReservationInvoices(Sale $sale): void
    {
        $reserveStock = self::reserveStockOnCreditReservations($sale->business_id);
        $invoices = CreditReceiptLineInvoice::query()
            ->where('business_id', $sale->business_id)
            ->where('sale_id', $sale->id)
            ->whereNull('reversed_at')
            ->lockForUpdate()
            ->get();

        foreach ($invoices as $invoice) {
            $line = CreditReceiptLine::query()
                ->where('business_id', $sale->business_id)
                ->lockForUpdate()
                ->find($invoice->credit_receipt_line_id);
            if (! $line) {
                continue;
            }

            $restoredInvoiced = bcsub(
                (string) $line->qty_invoiced,
                (string) $invoice->quantity,
                ProductQuantityPolicy::SCALE,
            );
            if (bccomp($restoredInvoiced, '0', ProductQuantityPolicy::SCALE) < 0) {
                throw new \LogicException('La reversa de la reserva excede la cantidad facturada.');
            }

            $restoredPending = bcsub(
                bcsub((string) $line->quantity, $restoredInvoiced, ProductQuantityPolicy::SCALE),
                (string) $line->qty_cancelled,
                ProductQuantityPolicy::SCALE,
            );
            $line->update([
                'qty_invoiced' => $restoredInvoiced,
                'qty_reserved' => $reserveStock ? ProductQuantityPolicy::minimum(
                    $restoredPending,
                    bcadd((string) $line->qty_reserved, (string) $invoice->quantity, ProductQuantityPolicy::SCALE),
                ) : '0',
            ]);
            $line = self::refreshLine($line->refresh());
            self::refreshReceipt($line->receipt);
            $invoice->update(['reversed_at' => now()]);
        }
    }

    private static function roundMoney(string $amount): string
    {
        return bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }
}
