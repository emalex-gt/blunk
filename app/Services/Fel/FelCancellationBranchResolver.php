<?php

namespace App\Services\Fel;

use App\Models\Branch;
use App\Models\Sale;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Support\BranchInventory;
use Illuminate\Support\Facades\DB;

final class FelCancellationBranchResolver
{
    /** The caller holds the sale lock. Never infer the branch from a session time window. */
    public function resolve(Sale $sale): Branch
    {
        $businessId = (int) $sale->business_id;
        $evidence = DB::table('sale_payments as payments')
            ->leftJoin('cash_register_sessions as sessions', 'sessions.id', '=', 'payments.cash_register_session_id')
            ->where('payments.sale_id', $sale->id)->where('payments.status', 'captured')
            ->get(['sessions.branch_id', 'sessions.business_id', 'payments.business_id as related_business_id']);

        $cashMovements = DB::table('cash_movements as movements')
            ->leftJoin('cash_register_sessions as sessions', 'sessions.id', '=', 'movements.cash_register_session_id')
            ->where('movements.reference_type', 'sale')->where('movements.reference_id', $sale->id)
            ->where('movements.type', 'sale_cash')
            ->get(['movements.branch_id', 'movements.business_id', 'sessions.business_id as related_business_id', 'sessions.branch_id as related_branch_id']);
        $evidence = $evidence->concat($cashMovements);

        foreach ([
            DB::table('manual_billing_controls')->where('sale_id', $sale->id),
            DB::table('cash_register_closing_corrections')->where('sale_id', $sale->id)->where('source_type', 'sale_cancellation'),
        ] as $query) {
            $evidence = $evidence->concat($query->get(['branch_id', 'business_id']));
        }
        $evidence = $evidence->concat(DB::table('fiscal_document_intents as intents')
            ->leftJoin('cash_register_sessions as sessions', 'sessions.id', '=', 'intents.cash_register_session_id')
            ->where('intents.finalized_sale_id', $sale->id)
            ->get(['intents.branch_id', 'intents.business_id', 'sessions.business_id as related_business_id', 'sessions.branch_id as related_branch_id']));
        $evidence = $evidence->concat(DB::table('sale_items as items')
            ->leftJoin('products', 'products.id', '=', 'items.product_id')
            ->where('items.sale_id', $sale->id)->selectRaw('NULL as branch_id')
            ->addSelect('items.business_id', 'products.business_id as related_business_id')->get());

        // The account is global per customer. Its opening branch is not the sale's branch.
        $evidence = $evidence->concat(DB::table('customer_account_movements as movements')
            ->leftJoin('customer_credit_accounts as accounts', 'accounts.id', '=', 'movements.customer_credit_account_id')
            ->where('movements.sale_id', $sale->id)->where('movements.type', 'charge')
            ->get(['movements.branch_id', 'movements.business_id', 'accounts.business_id as related_business_id',
                'movements.customer_id', 'accounts.customer_id as related_customer_id']));
        foreach (['original_cash_register_session_id', 'correction_cash_register_session_id'] as $sessionKey) {
            $evidence = $evidence->concat(DB::table('cash_register_closing_corrections as corrections')
                ->join('cash_register_sessions as sessions', 'sessions.id', '=', 'corrections.'.$sessionKey)
                ->where('corrections.sale_id', $sale->id)->where('corrections.source_type', 'sale_cancellation')
                ->get(['corrections.branch_id', 'corrections.business_id', 'sessions.business_id as related_business_id', 'sessions.branch_id as related_branch_id']));
        }

        $evidence = $evidence->concat(DB::table('credit_receipt_line_invoice as allocations')
            ->join('credit_receipt_lines as lines', 'lines.id', '=', 'allocations.credit_receipt_line_id')
            ->join('credit_receipts as receipts', 'receipts.id', '=', 'lines.credit_receipt_id')
            ->leftJoin('sale_items as sold', 'sold.id', '=', 'allocations.sale_line_id')
            ->where('allocations.sale_id', $sale->id)
            ->get(['lines.branch_id', 'allocations.business_id', 'lines.business_id as related_business_id',
                'receipts.business_id as receipt_business_id', 'receipts.branch_id as related_branch_id',
                'sold.sale_id as related_sale_id']));

        $branches = $sale->branch_id === null ? [] : [(int) $sale->branch_id => true];
        foreach ($evidence as $row) {
            if (($row->business_id !== null && (int) $row->business_id !== $businessId)
                || (isset($row->related_business_id) && (int) $row->related_business_id !== $businessId)
                || (property_exists($row, 'receipt_business_id') && (int) $row->receipt_business_id !== $businessId)) {
                throw new FelException('La evidencia histórica de sucursal no pertenece al mismo negocio.');
            }
            if (isset($row->related_customer_id)
                && ((int) $row->related_customer_id !== (int) $row->customer_id || (int) $row->customer_id !== (int) $sale->customer_id)) {
                throw new FelException('El cargo histórico no corresponde al cliente de la venta.');
            }
            if (isset($row->related_sale_id) && (int) $row->related_sale_id !== (int) $sale->id) {
                throw new FelException('La asignación histórica de reserva corresponde a otra venta.');
            }
            if ($row->branch_id !== null && isset($row->related_branch_id) && (int) $row->branch_id !== (int) $row->related_branch_id) {
                throw new FelException('Las evidencias históricas indican sucursales contradictorias.');
            }
            if ($row->branch_id !== null) {
                $branches[(int) $row->branch_id] = true;
            }
            if (isset($row->related_branch_id)) {
                $branches[(int) $row->related_branch_id] = true;
            }
        }

        if (count($branches) !== 1) {
            throw new FelException($branches === []
                ? 'Falta evidencia histórica para identificar la sucursal de la venta.'
                : 'Las evidencias históricas indican sucursales contradictorias.');
        }

        return $this->branch($businessId, array_key_first($branches));
    }

    public function authorize(User $actor, Sale $sale, Branch $branch): void
    {
        if ($actor->is_super_admin) {
            // A historical branch can be inactive without being replaced by another branch.
            return;
        }
        abort_unless((int) $actor->business_id === (int) $sale->business_id && $branch->is_active, 403);
        if ($sale->branch_id === null || BranchInventory::branchesEnabled((int) $sale->business_id)) {
            app(BranchAccessService::class)->assertCanAccessBranch($actor, $branch, (int) $sale->business_id);
        }
    }

    public function authorizeFiscalRepair(User $actor, Sale $sale): void
    {
        if ($actor->is_super_admin) {
            return;
        }

        $businessId = (int) $sale->business_id;
        if ($sale->branch_id !== null) {
            $this->authorize($actor, $sale, $this->branch($businessId, (int) $sale->branch_id));
        } elseif (BranchInventory::branchesEnabled($businessId)) {
            abort_unless(app(BranchAccessService::class)->canAccessAllBranches($actor, $businessId), 403);
        }
    }

    private function branch(int $businessId, int $branchId): Branch
    {
        return Branch::query()->where('business_id', $businessId)->find($branchId)
            ?? throw new FelException('La sucursal de la venta no pertenece al mismo negocio.');
    }
}
