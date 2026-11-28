<?php

namespace App\Services\Credits;

use App\Support\Credits;
use Illuminate\Support\Facades\DB;

final class CreditReservationPrintReadService
{
    /** The single SQL statement keeps receipt balances, lines and allocations on the same PostgreSQL snapshot. */
    public function pending(int $businessId, int $customerId, ?int $branchId): array
    {
        $open = ['pending', 'partially_invoiced'];
        $allocations = DB::table('credit_receipt_line_invoice as invoice')
            ->where('invoice.business_id', $businessId)
            ->whereColumn('invoice.credit_receipt_line_id', 'line.id')
            ->whereNull('invoice.reversed_at')
            ->selectRaw('COALESCE(SUM(invoice.quantity), 0) AS quantity')
            ->selectRaw('COALESCE(SUM(invoice.subtotal_before_discount), 0) AS gross')
            ->selectRaw('COALESCE(SUM(invoice.line_discount_amount + invoice.general_discount_amount), 0) AS discounts')
            ->selectRaw('COUNT(*) FILTER (WHERE invoice.subtotal_before_discount IS NULL OR invoice.line_discount_amount IS NULL OR invoice.general_discount_amount IS NULL) AS incomplete');
        $rows = DB::table('credit_receipts as receipt')
            ->leftJoin('credit_receipt_lines as line', fn ($join) => $join
                ->on('line.credit_receipt_id', '=', 'receipt.id')
                ->on('line.business_id', '=', 'receipt.business_id')
                ->where(fn ($query) => $query->where('line.qty_pending', '<>', 0)
                    ->orWhere('line.pending_total', '<>', 0)
                    ->orWhereRaw('line.quantity <> line.qty_invoiced + line.qty_cancelled')))
            ->leftJoinLateral($allocations, 'allocation')
            ->where('receipt.business_id', $businessId)->where('receipt.customer_id', $customerId)
            ->when($branchId !== null, fn ($query) => $query->where('receipt.branch_id', $branchId))
            ->where(fn ($query) => $query->whereIn('receipt.status', $open)->orWhere('receipt.pending_total', '<>', 0)->orWhereNotNull('line.id'))
            ->orderBy('receipt.receipt_number')->orderBy('line.id')
            ->select([
                'receipt.id as receipt_id', 'receipt.receipt_number', 'receipt.status as receipt_status',
                'receipt.pending_total as header_balance', 'receipt.snapshot_version',
                'line.id as line_id', 'line.status as line_status', 'line.product_name', 'line.sku', 'line.quantity',
                'line.qty_pending', 'line.qty_invoiced', 'line.qty_cancelled', 'line.unit_price', 'line.pending_total',
                'line.discount_amount', 'line.subtotal_before_discount',
                'allocation.quantity as allocated_quantity', 'allocation.gross as allocated_gross',
                'allocation.discounts as allocated_discounts', 'allocation.incomplete as incomplete_allocations',
            ])->selectRaw('line.branch_id IS NOT DISTINCT FROM receipt.branch_id AS matches_branch')->get();

        $lines = [];
        $issues = [];
        $unknownDiscounts = [];
        $balance = '0.00';
        foreach ($rows->groupBy('receipt_id') as $receiptRows) {
            $receipt = $receiptRows->first();
            $reference = Credits::formatNumber((int) $receipt->receipt_number);
            $receiptOpen = in_array($receipt->receipt_status, $open, true);
            $lineBalance = '0.00';
            $included = false;
            foreach ($receiptRows as $line) {
                if ($line->line_id === null) {
                    continue;
                }
                $expectedQuantity = bcsub(bcsub($line->quantity, $line->qty_invoiced, 4), $line->qty_cancelled, 4);
                $hasPending = bccomp($line->qty_pending, '0', 4) > 0;
                if (! $line->matches_branch || ! $receiptOpen || ! in_array($line->line_status, $open, true)
                    || ! $hasPending || bccomp($expectedQuantity, $line->qty_pending, 4) !== 0
                    || bccomp($line->pending_total, '0', 2) < 0) {
                    $issues[$reference] = $reference;
                    continue;
                }

                [$discount, $amountMismatch] = $this->pendingDiscount($line);
                if ($amountMismatch) {
                    $issues[$reference] = $reference;
                } elseif ($discount === null) {
                    $unknownDiscounts[$reference] = $reference;
                }

                $included = true;
                $lineBalance = bcadd($lineBalance, $line->pending_total, 2);
                $lines[] = [
                    'reference' => $reference,
                    'name' => $line->product_name,
                    'code' => $line->sku,
                    'quantity' => $line->qty_pending,
                    'unit_price' => $line->unit_price,
                    'discount' => $discount,
                    'amount' => $line->pending_total,
                ];
            }
            if (($receiptOpen && ! $included) || bccomp($lineBalance, $receipt->header_balance, 2) !== 0) {
                $issues[$reference] = $reference;
            }
            $balance = bcadd($balance, $lineBalance, 2);
        }

        return compact('lines', 'balance', 'issues', 'unknownDiscounts');
    }

    /** @return array{0: ?string, 1: bool} Discount and whether the recorded amount contradicts the evidence. */
    private function pendingDiscount(object $line): array
    {
        if (bccomp($line->qty_pending, $line->quantity, 4) === 0) {
            $gross = $line->subtotal_before_discount ?? bcadd(bcmul($line->quantity, $line->unit_price, 8), '0.005', 2);
            $discount = $line->discount_amount;
        } elseif ((int) $line->snapshot_version === 1 && $line->subtotal_before_discount !== null
            && (int) $line->incomplete_allocations === 0 && bccomp($line->qty_cancelled, '0', 4) === 0
            && bccomp($line->allocated_quantity, $line->qty_invoiced, 4) === 0) {
            $gross = bcsub($line->subtotal_before_discount, $line->allocated_gross, 2);
            $discount = bcsub($line->discount_amount, $line->allocated_discounts, 2);
        } elseif ($line->snapshot_version === null && bccomp($line->discount_amount, '0', 2) === 0) {
            $gross = bcadd(bcmul($line->qty_pending, $line->unit_price, 8), '0.005', 2);
            $discount = '0.00';
        } else {
            return [null, false];
        }

        $matches = bccomp($discount, '0', 2) >= 0
            && bccomp(bcsub($gross, $discount, 2), $line->pending_total, 2) === 0;

        return [$matches ? $discount : null, ! $matches];
    }
}
