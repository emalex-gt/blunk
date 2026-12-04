<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Support\BranchInventory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class ManualBillingInventory
{
    public function eligibleProducts(Branch $branch): Builder
    {
        $products = Product::query()->where('products.business_id', $branch->business_id)
            ->where('products.requires_manual_billing_control', true);
        BranchInventory::restrictProductsToBranch($products, $branch->business_id, $branch->id);

        return $products;
    }

    public function openings(Branch $branch): QueryBuilder
    {
        return DB::table('manual_billing_inventory_openings')
            ->where('business_id', $branch->business_id)->where('branch_id', $branch->id);
    }

    public function rows(Branch $branch): Builder
    {
        $openings = $this->openings($branch);
        $controls = DB::table('manual_billing_control_items as items')
            ->join('manual_billing_controls as controls', 'controls.id', '=', 'items.manual_billing_control_id')
            ->leftJoin('sales as sale', fn ($join) => $join->on('sale.id', '=', 'controls.sale_id')
                ->on('sale.business_id', '=', 'controls.business_id')->on('sale.branch_id', '=', 'controls.branch_id'))
            ->leftJoinSub($openings, 'opening', 'opening.product_id', '=', 'items.product_id')
            ->where('controls.business_id', $branch->business_id)->where('controls.branch_id', $branch->id)
            ->select('items.product_id')->selectRaw("
                SUM(items.quantity) FILTER (WHERE controls.status = 'pending') AS pending,
                SUM(items.quantity) FILTER (WHERE controls.status = 'confirmed') AS confirmed,
                SUM(items.quantity) FILTER (WHERE controls.status = 'confirmed' AND controls.resolved_at >= opening.effective_at) AS confirmed_out,
                SUM(items.quantity) FILTER (WHERE controls.status = 'confirmed' AND sale.status = 'cancelled') AS confirmed_cancelled_sale,
                SUM(items.quantity) FILTER (WHERE controls.status = 'not_invoiced') AS not_invoiced
            ")->groupBy('items.product_id');
        $adjustments = DB::table('manual_billing_adjustments as adjustment')
            ->leftJoinSub($openings, 'opening', 'opening.product_id', '=', 'adjustment.product_id')
            ->where('adjustment.business_id', $branch->business_id)->where('adjustment.branch_id', $branch->id)
            ->select('adjustment.product_id')->selectRaw('SUM(adjustment.quantity) FILTER (WHERE adjustment.created_at >= opening.effective_at) AS net')
            ->groupBy('adjustment.product_id');
        $movements = DB::table('stock_movements as movement')
            ->joinSub($openings, 'opening', 'opening.product_id', '=', 'movement.product_id')
            ->where('movement.business_id', $branch->business_id)->where('movement.branch_id', $branch->id)
            ->whereColumn('movement.created_at', '>=', 'opening.effective_at')
            ->whereIn('movement.type', ['purchase', 'purchase_cancellation', 'transfer_in', 'transfer_out', 'transfer_cancellation_in', 'transfer_cancellation_out'])
            ->select('movement.product_id')->selectRaw("
                SUM(movement.quantity) FILTER (WHERE movement.type IN ('purchase', 'purchase_cancellation')) AS purchases,
                SUM(movement.quantity) FILTER (WHERE movement.type IN ('transfer_in', 'transfer_out', 'transfer_cancellation_in', 'transfer_cancellation_out')) AS transfers
            ")->groupBy('movement.product_id');

        return Product::query()->where('products.business_id', $branch->business_id)
            ->leftJoinSub($this->eligibleProducts($branch)->select('products.id'), 'eligible', 'eligible.id', '=', 'products.id')
            ->leftJoinSub($openings, 'opening', 'opening.product_id', '=', 'products.id')
            ->leftJoinSub($controls, 'controls', 'controls.product_id', '=', 'products.id')
            ->leftJoinSub($adjustments, 'adjustments', 'adjustments.product_id', '=', 'products.id')
            ->leftJoinSub($movements, 'movements', 'movements.product_id', '=', 'products.id')
            ->leftJoin('product_branch_stocks as stock', fn ($join) => $join->on('stock.product_id', '=', 'products.id')
                ->on('stock.business_id', '=', 'products.business_id')->where('stock.branch_id', $branch->id))
            ->where(fn ($query) => $query->whereNotNull('eligible.id')
                ->orWhereNotNull('opening.product_id')->orWhereNotNull('controls.product_id')->orWhereNotNull('adjustments.product_id'))
            ->select(['products.id', 'products.name', 'products.code', 'products.barcode', 'opening.effective_at as opening_at'])
            ->withCasts(['eligible_for_opening' => 'boolean'])
            ->selectRaw('
                (eligible.id IS NOT NULL AND opening.product_id IS NULL) AS eligible_for_opening,
                ROUND(COALESCE(stock.stock, 0), 4) AS physical_stock,
                ROUND(COALESCE(controls.pending, 0), 4) AS pending,
                ROUND(COALESCE(controls.confirmed, 0), 4) AS confirmed,
                ROUND(COALESCE(controls.confirmed_cancelled_sale, 0), 4) AS confirmed_cancelled_sale,
                ROUND(COALESCE(controls.not_invoiced, 0), 4) AS not_invoiced,
                opening.quantity AS opening_quantity,
                CASE WHEN opening.product_id IS NOT NULL THEN ROUND(COALESCE(movements.purchases, 0), 4) END AS purchases_net,
                CASE WHEN opening.product_id IS NOT NULL THEN ROUND(COALESCE(movements.transfers, 0), 4) END AS transfers_net,
                CASE WHEN opening.product_id IS NOT NULL THEN ROUND(COALESCE(controls.confirmed_out, 0), 4) END AS confirmed_out,
                CASE WHEN opening.product_id IS NOT NULL THEN ROUND(COALESCE(adjustments.net, 0), 4) END AS adjustments_net,
                ROUND(opening.quantity + COALESCE(movements.purchases, 0) + COALESCE(movements.transfers, 0)
                    - COALESCE(controls.confirmed_out, 0) + COALESCE(adjustments.net, 0), 4) AS stock_control
            ');
    }
}
