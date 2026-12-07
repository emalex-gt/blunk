<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ParetoReport
{
    public function __construct(private Builder $sales, private int $businessId) {}

    public function cohorts(): Builder
    {
        return DB::query()->fromSub(CommercialReportSales::customerCohorts($this->sales, $this->businessId), 'classified_sales');
    }

    public function ranking(Builder $cohorts): Builder
    {
        $grouped = CommercialReportSales::customerTotals((clone $cohorts)->where('cohort', 'identified'),
            ['customer_id', 'customer']);
        $ranked = DB::query()->fromSub($grouped, 'customers')
            ->selectRaw('customers.*, row_number() over (order by total desc, customer_id) as position,
                sum(total) over (order by total desc, customer_id rows unbounded preceding) as cumulative,
                ntile(100) over (order by total desc, customer_id) as chart_bucket');

        return DB::query()->fromSub($ranked, 'ranked_customers');
    }

    public function chart(Builder $ranking, string $total): array
    {
        $points = (clone $ranking)->groupBy('chart_bucket')->orderBy('chart_bucket')
            ->selectRaw('max(position) as position, max(cumulative) as cumulative')->get();

        return [['position' => 0, 'value' => 0], ...$points->map(fn ($point) => [
            'position' => (int) $point->position, 'value' => self::percentage($point->cumulative, $total),
        ])];
    }

    public static function percentage(string $part, string $total): float
    {
        return round((float) bcdiv(bcmul($part, '100', 4), $total, 6), 2);
    }
}
