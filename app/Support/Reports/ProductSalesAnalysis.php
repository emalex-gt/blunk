<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProductSalesAnalysis
{
    public const UNKNOWN = 'unknown';

    public function __construct(private Builder $sales, private BranchReportScope $scope, private ReportDateRange $range) {}

    public function lines(): Builder
    {
        // The local FEL builder emits UNI for every item. Only a distinct declaration matched
        // to the historical line (including its quantity and amount) establishes a measure.
        $declaration = DB::query()
            ->fromRaw("jsonb_array_elements(case when jsonb_typeof(fiscal.request_payload->'Items') = 'array'
                then fiscal.request_payload->'Items' else '[]'::jsonb end) as item(evidence)")
            ->whereRaw("evidence->>'Description' = sale_items.product_name")
            ->whereRaw("case when evidence->>'Qty' ~ '^[0-9]{1,14}(\.[0-9]{1,8})?$'
                then (evidence->>'Qty')::numeric end = sale_items.quantity")
            ->whereRaw("case when evidence#>>'{Totals,TotalItem}' ~ '^-?[0-9]{1,14}(\.[0-9]{1,8})?$'
                then (evidence#>>'{Totals,TotalItem}')::numeric end = coalesce(sale_items.total_after_discount, sale_items.total)")
            ->selectRaw("case when count(distinct coalesce(upper(btrim(evidence->>'UnitOfMeasure')), '')) = 1
                then max(upper(btrim(evidence->>'UnitOfMeasure'))) end as code");
        $facts = (clone $this->sales)->join('sale_items', 'sale_items.sale_id', '=', 'commercial_sales.id')
            ->where('sale_items.business_id', $this->scope->businessId)
            ->leftJoinLateral($declaration, 'measure')
            ->select('sale_items.sale_id', 'sale_items.product_id', 'sale_items.product_name', 'sale_items.quantity')
            ->selectRaw("case when measure.code ~ '^[A-Z0-9]{2,5}$' and measure.code <> 'UNI'
                then measure.code else ? end as unit, coalesce(sale_items.total_after_discount, sale_items.total) as total", [self::UNKNOWN]);

        return DB::query()->fromSub($facts, 'product_sales');
    }

    public function ranked(Builder $lines, string $rankBy): Builder
    {
        return (clone $lines)->groupBy('product_id', 'unit')
            ->groupByRaw('case when unit = ? then product_name end', [self::UNKNOWN])
            ->selectRaw('product_id, max(product_name) as product, unit, sum(quantity) as quantity, sum(total) as total')
            ->orderByDesc($rankBy === 'quantity' ? 'quantity' : 'total')
            ->orderBy('product_id')->orderBy('product')->orderBy('unit');
    }

    public function unallocatedRefunds(Builder $lines): string
    {
        // Returns that cancelled the sale and customer refunds for corrected amounts
        // already have their commercial effect in the current sale cohort.
        return (string) DB::table('sale_refunds')
            ->where('business_id', $this->scope->businessId)->where('branch_id', $this->scope->branch->id)
            ->where('status', 'confirmed')->whereNull('route_commercial_correction_id')
            ->where('refunded_at', '<', $this->range->endExclusive())
            ->whereIn('sale_id', (clone $lines)->select('sale_id'))->sum('amount');
    }
}
