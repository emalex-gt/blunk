<?php

namespace App\Support\Reports;

use App\Models\Customer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ParetoReport
{
    public function __construct(private Builder $sales, private int $businessId) {}

    public function cohorts(): Builder
    {
        $generic = Customer::query()->where('business_id', $this->businessId)->genericFinalConsumer()->select('id');
        $classified = (clone $this->sales)
            ->leftJoin('customers as identity', fn ($join) => $join->on('identity.id', '=', 'commercial_sales.customer_id')
                ->where('identity.business_id', $this->businessId))
            ->leftJoinSub($generic, 'generic', 'generic.id', '=', 'identity.id')
            ->selectRaw("identity.id as customer_id, identity.name as customer, commercial_sales.total,
                case when generic.id is not null or upper(regexp_replace(btrim(commercial_sales.customer_name), '\s+', ' ', 'g')) = 'CONSUMIDOR FINAL'
                    then 'final' when identity.id is null or nullif(btrim(identity.name), '') is null
                    then 'unidentified' else 'identified' end as cohort");

        return DB::query()->fromSub($classified, 'classified_sales');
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
