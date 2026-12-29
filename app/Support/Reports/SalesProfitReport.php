<?php

namespace App\Support\Reports;

use App\Models\CashExpense;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SalesProfitReport
{
    public function __construct(private BranchReportScope $scope, private ReportDateRange $range, private string $currency) {}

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
        $currency = CommercialReportSales::currencyExpression();
        $measured = CommercialReportSales::withDocument($sales, $this->scope->businessId)
            ->leftJoinSub($items, 'costs', 'costs.sale_id', '=', 'commercial_sales.id')
            ->leftJoinSub($unreconciledRefunds, 'refunds', 'refunds.sale_id', '=', 'commercial_sales.id')
            ->select('commercial_sales.*')
            ->selectRaw($currency.' as currency', [$this->currency])
            ->selectRaw('coalesce(lines, 0) as lines, coalesce(costed_lines, 0) as costed_lines,
                historical_cost, coalesce(refunded, 0) as unallocated_refunds,
                coalesce(lines > 0 and costed_lines = lines and line_revenue = total and refunds.sale_id is null
                    and '.$currency.' = ?, false) as verified', [$this->currency, $this->currency]);

        return DB::query()->fromSub($measured, 'profit_facts');
    }

    public function totals(Builder $facts): object
    {
        return (clone $facts)->selectRaw($this->totalsSql())->first();
    }

    public function basis(object $row): string
    {
        return match (true) {
            $row->verified => 'Importes registrados y costo histórico',
            $row->currency !== $this->currency => 'Moneda fiscal distinta de la del negocio',
            (float) $row->unallocated_refunds > 0 => 'Devolución sin desglose de ingreso y costo',
            (int) $row->lines === 0 || (int) $row->lines !== (int) $row->costed_lines => 'Costo histórico insuficiente',
            default => 'Detalle de venta sin conciliar',
        };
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

    public function overview(object $totals, string $expenses): array
    {
        $sales = (int) $totals->sale_count;
        $verified = (int) $totals->verified_sales;
        $currency = $totals->currency ?? $this->currency;
        $comparable = (int) $totals->currency_count <= 1 && $currency === $this->currency;
        $revenue = $comparable ? (float) $totals->revenue : null;
        $cost = $comparable && $totals->supported_cost !== null ? (float) $totals->supported_cost : null;
        $profit = $cost === null ? null : bcsub($totals->supported_revenue, $totals->supported_cost, 2);
        $result = $profit !== null ? bcsub($profit, $expenses, 2) : null;
        $nonNegative = (int) $totals->negative_sales === 0;
        $coverage = $revenue > 0 && $nonNegative
            ? round((float) $totals->supported_revenue / $revenue * 100, 2) : null;

        $distribution = null;
        if ($result !== null && $revenue > 0 && $nonNegative && (int) $totals->refund_count === 0
            && bccomp($totals->supported_cost, '0', 2) >= 0 && bccomp($totals->unsupported_revenue, '0', 2) >= 0
            && bccomp($expenses, '0', 2) >= 0 && bccomp($result, '0', 2) >= 0) {
            $sum = bcadd(bcadd($totals->supported_cost, $expenses, 2), $result, 2);
            if (bccomp(bcadd($sum, $totals->unsupported_revenue, 2), $totals->revenue, 2) === 0) {
                $distribution = [(float) $totals->supported_cost, (float) $expenses, (float) $result, (float) $totals->unsupported_revenue];
            }
        }

        return [
            'currency' => (int) $totals->currency_count <= 1 ? $currency : null, 'expenseCurrency' => $this->currency,
            'revenue' => $revenue, 'cost' => $cost, 'profit' => $profit === null ? null : (float) $profit,
            'margin' => $profit !== null && (float) $totals->supported_revenue > 0
                ? round((float) $profit / (float) $totals->supported_revenue * 100, 2) : null,
            'expenses' => (float) $expenses,
            'result' => $result !== null && $verified === $sales ? (float) $result : null,
            'partialResult' => $result !== null && $verified < $sales ? (float) $result : null,
            'distribution' => $distribution,
            'sales' => $sales, 'verified' => $verified,
            'lines' => (int) $totals->total_lines, 'costedLines' => (int) $totals->known_cost_lines,
            'unsupported' => $comparable ? (float) $totals->unsupported_revenue : null,
            'refunds' => $comparable ? (float) $totals->unallocated_refunds : null,
            'amountCoverage' => $coverage, 'salesCoverage' => $sales ? round($verified / $sales * 100, 2) : null,
            'showCurrency' => ! $comparable,
        ];
    }

    private function totalsSql(): string
    {
        return 'count(*) as sale_count, count(*) filter (where verified) as verified_sales,
            count(distinct currency) as currency_count, min(currency) as currency,
            count(*) filter (where total < 0) as negative_sales,
            count(*) filter (where unallocated_refunds <> 0) as refund_count,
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
