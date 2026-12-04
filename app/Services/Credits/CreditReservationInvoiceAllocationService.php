<?php

namespace App\Services\Credits;

use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\Credits;
use App\Support\Inventory\ProductQuantityPolicy;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Persists the exact, already-authorized monetary allocation of a snapshot line. */
final class CreditReservationInvoiceAllocationService
{
    public function __construct(private readonly CreditReservationInvoiceReadService $reader)
    {
    }

    /** The caller owns the transaction and has already locked the reservation line. */
    public function persist(Sale $sale, SaleItem $saleItem, CreditReceiptLine $line, array $planLine): CreditReceiptLineInvoice
    {
        if (($planLine['commercial_mode'] ?? null) !== 'snapshot'
            || (int) ($planLine['credit_line_id'] ?? 0) !== (int) $line->id
            || (int) ($planLine['sale_id'] ?? $sale->id) !== (int) $sale->id) {
            throw new LogicException('La asignación comercial de la reserva no coincide con la venta.');
        }

        $existing = CreditReceiptLineInvoice::query()
            ->where('business_id', $sale->business_id)
            ->where('credit_receipt_line_id', $line->id)
            ->where('sale_id', $sale->id)
            ->lockForUpdate()
            ->first();
        $quantity = ProductQuantityPolicy::canonical($planLine['quantity']);
        $version = $planLine['commercial_contract_version'] ?? 1;
        if (! in_array($version, [1, CreditReservationCommercialInvoice::VERSION], true)) {
            throw ValidationException::withMessages(['items' => 'Versión de facturación de reserva no admitida.']);
        }
        $v2 = $version === CreditReservationCommercialInvoice::VERSION;
        $original = $v2 ? ($planLine['original'] ?? []) : $planLine;
        $commercial = [];
        if ($v2) {
            if ((int) $saleItem->product_id !== (int) $line->product_id
                || ProductQuantityPolicy::compare($saleItem->quantity, $quantity) !== 0
                || (int) $sale->business_id !== (int) $line->business_id
                || (int) $sale->branch_id !== (int) $line->branch_id) {
                throw ValidationException::withMessages(['items' => 'La venta no coincide con la cantidad o el alcance de la reserva.']);
            }
            CreditReservationCommercialInvoice::assertOriginal($planLine, $original);
            CreditReservationCommercialInvoice::assertMatchesSaleItem($planLine, $saleItem);
            $commercial = ['commercial_contract_version' => $version, 'definitive_commercial' => $planLine['definitive']];
        }
        if ($existing) {
            // A repeated commercial finalization is idempotent only if it
            // refers to the exact same active allocation. Never accept a
            // changed frozen plan or reactivate a previously reversed row.
            if ($existing->reversed_at !== null
                || (int) $existing->sale_line_id !== (int) $saleItem->id
                || ProductQuantityPolicy::compare((string) $existing->quantity, $quantity) !== 0) {
                throw new LogicException('La asignación comercial existente no coincide con el plan fiscal o fue revertida.');
            }

            foreach ([
                'subtotal_before_discount' => 'gross',
                'line_discount_amount' => 'line_discount',
                'general_discount_amount' => 'general_discount',
                'total_after_discount' => 'net',
                'amount' => 'net',
            ] as $field => $key) {
                if ($existing->{$field} === null
                    || bccomp((string) $existing->{$field}, (string) $original[$key], 2) !== 0) {
                    throw new LogicException('La asignación comercial existente tiene importes distintos del plan original.');
                }
            }
            if (($existing->commercial_contract_version ?? 1) !== $version
                || ($v2 && $existing->definitive_commercial != $commercial['definitive_commercial'])) {
                throw new LogicException('La asignación existente tiene condiciones definitivas distintas.');
            }

            return $existing;
        }
        if ($v2) {
            $line->load([
                'receipt:id,business_id,branch_id,customer_id,receipt_number,snapshot_version',
                'product:id,business_id,name,allow_decimal_quantity',
                'invoices' => fn ($query) => $query->whereNull('reversed_at')->orderBy('id')->lockForUpdate(),
            ]);
            $current = $this->reader->preview($line, $quantity)['commercial'];
            CreditReservationCommercialInvoice::assertOriginal($planLine, ['unit_price' => (string) $line->unit_price] + $current);
        }
        $allocation = CreditReceiptLineInvoice::query()->create([
            'business_id' => $sale->business_id,
            'credit_receipt_line_id' => $line->id,
            'sale_id' => $sale->id,
            'sale_line_id' => $saleItem->id,
            'quantity' => $quantity,
            // Legacy rows without snapshot keep the historical sale amount;
            // for snapshots this alias continues to mirror the original net.
            'amount' => $original['net'],
            'subtotal_before_discount' => $original['gross'],
            'line_discount_amount' => $original['line_discount'],
            'general_discount_amount' => $original['general_discount'],
            'total_after_discount' => $original['net'],
            ...$commercial,
        ]);

        $line->update([
            'qty_invoiced' => bcadd((string) $line->qty_invoiced, $quantity, ProductQuantityPolicy::SCALE),
        ]);
        $line = Credits::refreshLine($line->refresh());
        $pending = '0.00';
        if (bccomp((string) $line->qty_pending, '0', ProductQuantityPolicy::SCALE) > 0) {
            $line->load(['receipt:id,business_id,branch_id,customer_id,receipt_number,snapshot_version', 'product:id,business_id,name,allow_decimal_quantity', 'invoices' => fn ($query) => $query->whereNull('reversed_at')->orderBy('id')]);
            $contract = $this->reader->lineContract($line);
            $pending = $contract['commercial']['pending']['net'] ?? '0.00';
        }
        $line->update(['pending_total' => $pending]);
        Credits::refreshReceipt($line->receipt);

        return $allocation;
    }

    /**
     * Reverses only active snapshot allocations for an already locked ordinary
     * sale under the inventory configuration lock. Rows remain as audit
     * evidence. Once reversed_at is set, retries leave the allocation intact.
     */
    public function reverseSale(Sale $sale): void
    {
        $lineIds = CreditReceiptLineInvoice::query()
            ->where('business_id', $sale->business_id)
            ->where('sale_id', $sale->id)
            ->whereNull('reversed_at')
            ->orderBy('credit_receipt_line_id')
            ->pluck('credit_receipt_line_id')
            ->unique()
            ->values();

        if ($lineIds->isEmpty()) {
            return;
        }

        $reserveStock = Credits::reserveStockOnCreditReservations($sale->business_id);

        /** @var Collection<int, CreditReceiptLine> $lines */
        $lines = CreditReceiptLine::query()
            ->where('business_id', $sale->business_id)
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $allocations = CreditReceiptLineInvoice::query()
            ->where('business_id', $sale->business_id)
            ->where('sale_id', $sale->id)
            ->whereNull('reversed_at')
            ->orderBy('credit_receipt_line_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($allocations as $allocation) {
            /** @var CreditReceiptLine|null $line */
            $line = $lines->get($allocation->credit_receipt_line_id);
            if (! $line) {
                throw new LogicException('La asignación de reserva no tiene una línea válida para revertir.');
            }

            $invoiced = bcsub((string) $line->qty_invoiced, (string) $allocation->quantity, ProductQuantityPolicy::SCALE);
            if (bccomp($invoiced, '0', ProductQuantityPolicy::SCALE) < 0) {
                throw new LogicException('La reversa de la reserva excede la cantidad facturada.');
            }

            $pending = bcsub(
                bcsub((string) $line->quantity, $invoiced, ProductQuantityPolicy::SCALE),
                (string) $line->qty_cancelled,
                ProductQuantityPolicy::SCALE,
            );
            $line->update([
                'qty_invoiced' => $invoiced,
                'qty_reserved' => $reserveStock ? ProductQuantityPolicy::minimum(
                    $pending,
                    bcadd((string) $line->qty_reserved, (string) $allocation->quantity, ProductQuantityPolicy::SCALE),
                ) : '0',
            ]);
            $allocation->update(['reversed_at' => now()]);
        }

        foreach ($lines as $line) {
            $line = Credits::refreshLine($line->refresh());
            $this->refreshSnapshotPendingTotal($line);
            Credits::refreshReceipt($line->receipt);
        }
    }

    private function refreshSnapshotPendingTotal(CreditReceiptLine $line): void
    {
        if (bccomp((string) $line->qty_pending, '0', ProductQuantityPolicy::SCALE) === 0) {
            return;
        }

        $line->load([
            'receipt:id,business_id,branch_id,customer_id,receipt_number,snapshot_version',
            'product:id,business_id,name,allow_decimal_quantity',
            'invoices' => fn ($query) => $query->whereNull('reversed_at')->orderBy('id'),
        ]);
        $contract = $this->reader->lineContract($line);
        if (($contract['commercial']['monetary_allocation_state'] ?? null) === 'complete') {
            $line->update(['pending_total' => $contract['commercial']['pending']['net']]);
        }
    }
}
