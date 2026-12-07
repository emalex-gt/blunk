<?php

namespace App\Support\Reports;

use App\Models\Customer;
use App\Models\RouteCommercialCorrection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CommercialReportSales
{
    public static function inPeriod(BranchReportScope $scope, ReportDateRange $range): Builder
    {
        return self::recognized($scope, $range, includeEarlier: false);
    }

    public static function through(BranchReportScope $scope, ReportDateRange $range): Builder
    {
        return self::recognized($scope, $range, includeEarlier: true);
    }

    private static function recognized(BranchReportScope $scope, ReportDateRange $range, bool $includeEarlier): Builder
    {
        $origins = DB::table('route_commercial_corrections as first')
            ->join('sales as original', 'original.id', '=', 'first.superseded_sale_id')
            ->where('first.business_id', $scope->businessId)->where('first.branch_id', $scope->branch->id)
            ->whereColumn('original.business_id', 'first.business_id')->whereColumn('original.branch_id', 'first.branch_id')
            ->whereNotExists(fn ($earlier) => $earlier->selectRaw('1')->from('route_commercial_corrections as earlier')
                ->whereColumn('earlier.replacement_sale_id', 'first.superseded_sale_id'))
            ->groupBy('first.pre_sale_id')->selectRaw('first.pre_sale_id,
                case when count(*) = 1 then min(original.created_at) end as created_at');
        $recognized = 'case when replacement.id is null then sales.created_at else origin.created_at end';
        $sales = DB::table('sales')
            ->leftJoin('route_commercial_corrections as replacement', fn ($join) => $join
                ->on('replacement.replacement_sale_id', '=', 'sales.id')
                ->on('replacement.business_id', '=', 'sales.business_id')
                ->on('replacement.branch_id', '=', 'sales.branch_id'))
            ->leftJoinSub($origins, 'origin', 'origin.pre_sale_id', '=', 'replacement.pre_sale_id')
            ->where('sales.business_id', $scope->businessId)->where('sales.branch_id', $scope->branch->id)
            ->where(fn ($query) => $query->where('sales.status', 'completed')->orWhereNull('sales.status'))
            ->whereNotExists(fn ($prior) => $prior->selectRaw('1')->from('route_commercial_corrections as prior')
                ->whereColumn('prior.superseded_sale_id', 'sales.id'))
            ->whereRaw("$recognized < ?", [$range->endExclusive()])
            ->when(! $includeEarlier, fn ($query) => $query->whereRaw("$recognized >= ?", [$range->start]))
            ->select('sales.id', 'sales.business_number', 'sales.customer_id', 'sales.customer_name',
                'sales.customer_doc_number', 'sales.electronic_document_id', 'sales.total', 'sales.is_credit_sale')
            ->selectRaw("$recognized as recognized_at");

        return DB::query()->fromSub($sales, 'commercial_sales');
    }

    public static function customerTotals(Builder $sales, array $dimensions): Builder
    {
        return $sales->addSelect($dimensions)->groupBy(array_values($dimensions))
            ->selectRaw('count(*) as sales_count, sum(total) as total');
    }

    public static function customerCohorts(Builder $sales, int $businessId): Builder
    {
        $generic = Customer::query()->where('business_id', $businessId)->genericFinalConsumer()->select('id');
        $classified = (clone $sales)
            ->leftJoin('customers as identity', fn ($join) => $join->on('identity.id', '=', 'commercial_sales.customer_id')
                ->where('identity.business_id', $businessId))
            ->leftJoinSub($generic, 'generic', 'generic.id', '=', 'identity.id')
            ->selectRaw("identity.id as customer_id, identity.name as customer, commercial_sales.id as sale_id,
                commercial_sales.total, commercial_sales.recognized_at,
                case when generic.id is not null or upper(regexp_replace(btrim(commercial_sales.customer_name), '\s+', ' ', 'g')) = 'CONSUMIDOR FINAL'
                    then 'final' when identity.id is null or nullif(btrim(identity.name), '') is null
                    then 'unidentified' else 'identified' end as cohort");
        return $classified;
    }

    public static function withDocument(Builder $sales, int $businessId): Builder
    {
        return $sales->leftJoin('electronic_documents as fiscal', fn ($join) => $join
            ->on('fiscal.id', '=', 'commercial_sales.electronic_document_id')
            ->on('fiscal.sale_id', '=', 'commercial_sales.id')
            ->where('fiscal.business_id', $businessId)->where('fiscal.status', 'certified'));
    }

    public static function filterCurrency(Builder $sales, string $currency, string $businessCurrency): Builder
    {
        return $sales->whereRaw(self::currencyExpression().' = ?', [$businessCurrency, $currency]);
    }

    public static function currencyExpression(): string
    {
        return "coalesce(nullif(upper(btrim(fiscal.request_payload#>>'{Header,Currency}')), ''), ?)";
    }

    public static function unallocatedRefunds(BranchReportScope $scope, ReportDateRange $range, Builder $saleIds): string
    {
        // A cancelled or superseded sale already leaves the commercial base. A route
        // correction refund repays money without being a second reduction of the sale.
        return (string) DB::table('sale_refunds')
            ->where('business_id', $scope->businessId)->where('branch_id', $scope->branch->id)
            ->where('status', 'confirmed')->whereNull('route_commercial_correction_id')
            ->where('refunded_at', '<', $range->endExclusive())
            ->whereIn('sale_id', $saleIds)->sum('amount');
    }

    public static function paymentComponents(BranchReportScope $scope, Builder $sales): Builder
    {
        $saleDates = (clone $sales)->select('id', 'recognized_at');
        $direct = DB::table('sale_payments')
            ->joinSub($saleDates, 'sale_dates', 'sale_dates.id', '=', 'sale_payments.sale_id')
            ->where('sale_payments.business_id', $scope->businessId)->where('sale_payments.status', 'captured')
            ->selectRaw("sale_id, case when method = 'bank_transfer' then 'transfer' else method end as method, amount");
        $carried = DB::table('sale_payments')
            ->join('route_commercial_corrections as prior', 'prior.superseded_sale_id', '=', 'sale_payments.sale_id')
            ->join('route_commercial_corrections as current', fn ($join) => $join
                ->on('current.pre_sale_id', '=', 'prior.pre_sale_id')->on('current.business_id', '=', 'prior.business_id')
                ->on('current.branch_id', '=', 'prior.branch_id'))
            ->joinSub($saleDates, 'sale_dates', 'sale_dates.id', '=', 'current.replacement_sale_id')
            ->where('sale_payments.business_id', $scope->businessId)->where('sale_payments.status', 'captured')
            ->where('prior.business_id', $scope->businessId)->where('prior.branch_id', $scope->branch->id)
            ->whereExists(RouteCommercialCorrection::recognizedPayment())
            ->selectRaw("current.replacement_sale_id as sale_id,
                case when sale_payments.method = 'bank_transfer' then 'transfer' else sale_payments.method end as method, sale_payments.amount");

        foreach ([$direct, $carried] as $components) {
            $components->whereNull('sale_payments.route_post_conversion_collection_id')
                ->where(fn ($query) => $query->whereNull('sale_payments.route_delivery_collection_id')
                    ->orWhereRaw('coalesce(sale_payments.collected_at, sale_payments.created_at) <= sale_dates.recognized_at'));
        }

        return DB::query()->fromSub($direct->unionAll($carried), 'components');
    }
}
