<?php

namespace App\Support\Reports;

use App\Models\CashExpense;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SalesProfitReport
{
    public function __construct(private BranchReportScope $scope, private ReportDateRange $range) {}

    public function facts(): Builder
    {
        $sales = CommercialReportSales::inPeriod($this->scope, $this->range);
        $items = DB::table('sale_items')->where('business_id', $this->scope->businessId)
            ->whereIn('sale_id', (clone $sales)->select('id'))
            ->groupBy('sale_id')->selectRaw('sale_id, count(*) as lines,
                count(*) filter (where total_cost > 0 and unit_cost > 0 and quantity > 0) as costed_lines,
                sum(total_cost) as historical_cost, sum(coalesce(total_after_discount, total)) as line_revenue');
        // A route correction has already changed commercial revenue. Its refund settles an overpayment.
        // Other refunds on live sales lack an independently reliable revenue and cost split.
        $unreconciledRefunds = $this->scoped('sale_refunds')->where('status', 'confirmed')
            ->whereNull('route_commercial_correction_id')->where('refunded_at', '<', $this->range->endExclusive())
            ->whereIn('sale_id', (clone $sales)->select('id'))
            ->groupBy('sale_id')->selectRaw('sale_id, sum(amount) as refunded');
        $measured = $sales->leftJoinSub($items, 'costs', 'costs.sale_id', '=', 'commercial_sales.id')
            ->leftJoinSub($unreconciledRefunds, 'refunds', 'refunds.sale_id', '=', 'commercial_sales.id')
            ->select('commercial_sales.*')->selectRaw('coalesce(lines, 0) as lines, coalesce(costed_lines, 0) as costed_lines,
                historical_cost, coalesce(refunded, 0) as unallocated_refunds,
                coalesce(lines > 0 and costed_lines = lines and line_revenue = total and refunds.sale_id is null, false) as verified');

        return DB::query()->fromSub($measured, 'profit_facts');
    }

    public function totals(Builder $facts): object
    {
        return (clone $facts)->selectRaw($this->totalsSql())->first();
    }

    public function grouped(Builder $facts, string $unit, string $zone): Builder
    {
        return $facts->selectRaw("date_trunc(?, recognized_at at time zone 'UTC' at time zone ?)::date as period", [$unit, $zone])
            ->selectRaw($this->totalsSql())->groupBy('period')->orderByDesc('period');
    }

    public function expenses(): string
    {
        return (string) $this->scoped('cash_expenses')->where('status', CashExpense::STATUS_ACTIVE)
            ->where('created_at', '>=', $this->range->start)->where('created_at', '<', $this->range->endExclusive())
            ->sum('amount');
    }

    private function totalsSql(): string
    {
        return 'count(*) as sale_count, count(*) filter (where verified) as verified_sales,
            coalesce(sum(lines), 0) as total_lines, coalesce(sum(costed_lines), 0) as known_cost_lines,
            coalesce(sum(total), 0) as revenue, sum(total) filter (where verified) as supported_revenue,
            sum(historical_cost) filter (where verified) as supported_cost,
            coalesce(sum(total) filter (where not verified), 0) as unsupported_revenue,
            coalesce(sum(unallocated_refunds), 0) as unallocated_refunds';
    }

    private function scoped(string $table): Builder
    {
        return DB::table($table)->where('business_id', $this->scope->businessId)->where('branch_id', $this->scope->branch->id);
    }
}
