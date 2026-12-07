<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CustomerActivityReport
{
    public function __construct(
        private BranchReportScope $scope,
        private ReportDateRange $range,
        private string $timezone,
    ) {}

    public function newCustomers(Builder $sales): array
    {
        $period = $this->periodTotals($sales);
        $buyers = DB::query()->fromSub($period, 'period_buyers')
            ->joinSub($this->firstPurchases(), 'history', 'history.customer_id', '=', 'period_buyers.customer_id');
        $summary = (clone $buyers)->selectRaw('count(*) as buyers, coalesce(sum(total), 0) as period_total,
            count(*) filter (where first_at >= ?) as observed_new,
            coalesce(sum(total) filter (where first_at >= ?), 0) as observed_total',
            [$this->range->start, $this->range->start])->first();

        return [
            $buyers->select('period_buyers.*', 'history.first_at', 'history.first_sale_id')
                ->where('history.first_at', '>=', $this->range->start)
                ->orderBy('history.first_at')->orderBy('history.first_sale_id')->orderBy('period_buyers.customer_id'),
            $summary,
        ];
    }

    public function departures(string $businessCurrency, int $minPurchases, int $minDays): Builder
    {
        $sales = CommercialReportSales::withDocument(CommercialReportSales::through($this->scope, $this->range), $this->scope->businessId);
        $byCurrency = $this->identified($sales, $businessCurrency)->groupBy('customer_id', 'customer', 'currency')
            ->selectRaw('customer_id, customer, currency, count(*) as purchases, max(recognized_at) as last_at, sum(total) as total');
        $days = $this->daysSince('max(last_at)');
        $historical = DB::query()->fromSub($byCurrency, 'currency_totals')->groupBy('customer_id', 'customer')
            ->selectRaw("customer_id, customer, sum(purchases) as purchases, max(last_at) as last_at, $days as days,
                jsonb_object_agg(currency, total::text) as totals", [$this->range->dateTo, $this->timezone]);

        return DB::query()->fromSub($historical, 'historical_buyers')
            ->where('purchases', '>', $minPurchases)->where('days', '>', $minDays)
            ->orderByDesc('days')->orderBy('customer_id');
    }

    public function consistency(Builder $sales): Builder
    {
        $period = $this->periodTotals($sales);
        $days = $this->daysSince('period_buyers.period_first_at');
        $observedAge = $this->daysSince('history.first_at');
        $buyers = DB::query()->fromSub($period, 'period_buyers')
            ->joinSub($this->firstPurchases(), 'history', 'history.customer_id', '=', 'period_buyers.customer_id')
            ->select('period_buyers.*', 'history.first_at')
            ->selectRaw("$days as days, $observedAge as observed_age",
                [$this->range->dateTo, $this->timezone, $this->range->dateTo, $this->timezone]);
        $scored = DB::query()->fromSub($buyers, 'buyer_days')->selectRaw('buyer_days.*,
            total * sales_count / nullif(days::numeric * days, 0) as score, round(total / sales_count, 2) as average');

        return DB::query()->fromSub($scored, 'scored_buyers')
            ->selectRaw('scored_buyers.*, round(score, 5) as display_score')
            ->orderByRaw('score desc nulls last')->orderBy('customer_id');
    }

    private function periodTotals(Builder $sales): Builder
    {
        return CommercialReportSales::customerTotals($this->identified($sales), ['customer_id', 'customer'])
            ->selectRaw('min(recognized_at) as period_first_at, max(recognized_at) as period_last_at');
    }

    private function firstPurchases(): Builder
    {
        // Look back across currencies so a currency change never makes an existing client new.
        return $this->identified(CommercialReportSales::through($this->scope, $this->range))
            ->selectRaw('distinct on (customer_id) customer_id, recognized_at as first_at, sale_id as first_sale_id')
            ->orderBy('customer_id')->orderBy('recognized_at')->orderBy('sale_id');
    }

    private function identified(Builder $sales, ?string $businessCurrency = null): Builder
    {
        $classified = CommercialReportSales::customerCohorts($sales, $this->scope->businessId);
        if ($businessCurrency !== null) {
            $classified->selectRaw(CommercialReportSales::currencyExpression().' as currency', [$businessCurrency]);
        }

        return DB::query()->fromSub($classified, 'classified_sales')->where('cohort', 'identified');
    }

    private function daysSince(string $timestamp): string
    {
        return "cast(? as date) - (timezone(?, $timestamp at time zone 'UTC'))::date";
    }
}
