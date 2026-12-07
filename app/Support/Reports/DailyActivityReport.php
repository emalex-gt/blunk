<?php

namespace App\Support\Reports;

use App\Models\CashRegisterSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DailyActivityReport
{
    private const OPENING_TYPES = ['opening', 'open', 'apertura'];

    public function __construct(private BranchReportScope $scope, private ReportDateRange $range) {}

    public function rows(string $method): Builder
    {
        $sales = CommercialReportSales::inPeriod($this->scope, $this->range);
        $components = CommercialReportSales::paymentComponents($this->scope, $sales)
            ->groupBy('sale_id', 'method')->selectRaw('sale_id, method, sum(amount) as amount');
        $paid = DB::query()->fromSub($components, 'methods')->groupBy('sale_id')
            ->selectRaw("sale_id, jsonb_object_agg(method, amount::text) as breakdown,
                sum(amount) filter (where method = ?) as selected_amount", [$method]);
        $entries = $sales->leftJoinSub($paid, 'payments', 'payments.sale_id', '=', 'commercial_sales.id')
            ->selectRaw("'sale' as kind, recognized_at as happened_at, commercial_sales.id as source_id,
                'sale' as origin, coalesce(business_number, commercial_sales.id)::text as document,
                customer_name as description, breakdown::text as method,
                case when is_credit_sale then 'Crédito' else 'Contado / sin crédito registrado' end as condition,
                ".($method === 'all' ? 'total' : 'selected_amount').' as amount');
        if ($method !== 'all') {
            $entries->where(fn ($query) => $query->whereNotNull('selected_amount')
                ->when($method === 'credit', fn ($query) => $query->orWhere('is_credit_sale', true)));
        }

        if (in_array($method, ['all', 'cash'], true)) {
            $entries->unionAll($this->cashMovements()->whereNotIn('cash_movements.type', self::OPENING_TYPES)
                ->selectRaw("case when cash_movements.type = 'closing_adjustment' then 'ledger_adjustment' else 'cash' end,
                    cash_movements.created_at, cash_movements.id, cash_movements.type,
                    concat(cash_movements.reference_type, ' #', cash_movements.reference_id), cash_movements.description,
                    'cash', null, cash_movements.amount"));
        }

        $credit = $this->scoped('customer_credit_payments')
            ->whereIn('status', ['completed', 'cancelled'])
            ->where(fn ($query) => $query->where('deferred_application', false)->orWhereNotNull('applied_at'))
            ->when($method !== 'all', fn ($query) => $query->whereIn('payment_method', $this->variants($method)));
        foreach (['application' => 'coalesce(applied_at, created_at)', 'cancellation' => 'cancelled_at'] as $event => $at) {
            $movementType = $event === 'application' ? 'credit_payment_cash' : 'credit_payment_cash_cancel';
            $entries->unionAll($this->during(clone $credit, $at)
                ->whereNotExists(fn ($movement) => $movement->selectRaw('1')->from('cash_movements')
                    ->whereColumn('cash_movements.business_id', 'customer_credit_payments.business_id')
                    ->where('cash_movements.reference_type', 'customer_credit_payment')->where('cash_movements.type', $movementType)
                    ->whereColumn('cash_movements.reference_id', 'customer_credit_payments.id'))
                ->selectRaw("'credit_payment', $at, id, ?, coalesce(payment_number, id)::text, reference,
                    payment_method, null, ".($event === 'application' ? 'amount' : '-amount'), [$movementType]));
        }

        foreach (['route_pre_sale_collections', 'route_delivery_collections', 'route_post_conversion_collections'] as $table) {
            $origin = str_replace('_collections', '_collection', $table);
            $kind = "case when $table.payment_method = 'cash' and ($table.custody_status = 'held_by_collector'
                or exists (select 1 from route_cash_settlement_items as item
                    join route_cash_settlements as settlement on settlement.id = item.route_cash_settlement_id
                    where item.{$origin}_id = $table.id and settlement.business_id = $table.business_id
                        and settlement.branch_id = $table.branch_id and settlement.confirmed_at is not null))
                then 'custody' else 'route_collection' end";
            $collections = $this->scoped($table)->whereNull('cash_movement_id')
                ->whereIn('status', ['captured', 'reversed', 'cancelled'])
                ->when($method !== 'all', fn ($query) => $query->whereIn('payment_method', $this->variants($method)));
            $entries->unionAll($this->during(clone $collections, 'collected_at')
                ->selectRaw("$kind, collected_at, id, ?, id::text, reference, payment_method, null, amount", [$table]));
            if ($table === 'route_pre_sale_collections') {
                $reversals = $this->during(clone $collections, 'cancelled_at');
                $at = 'cancelled_at';
            } else {
                $reversals = $collections->join($origin.'_reversals as reversal', fn ($join) => $join
                    ->on("reversal.{$origin}_id", '=', "$table.id")
                    ->on('reversal.business_id', '=', "$table.business_id")
                    ->on('reversal.branch_id', '=', "$table.branch_id"));
                $at = 'reversal.reversed_at';
                $this->during($reversals, $at);
            }
            $entries->unionAll($reversals->selectRaw("$kind,
                $at, $table.id, ?, $table.id::text, 'Reversión de cobro', $table.payment_method, null, -$table.amount",
                [$table.'_reversal']));
        }

        $entries->unionAll($this->during($this->scoped('sale_refunds'), 'refunded_at')
            ->where('status', 'confirmed')->whereNull('cash_movement_id')
            ->when($method !== 'all', fn ($query) => $query->whereIn('refund_method', $this->variants($method)))
            ->selectRaw("case when refund_source = 'custody' then 'custody' else 'refund' end,
                refunded_at, id, 'sale_refund', sale_id::text, coalesce(reason, reference), refund_method, null, -amount"));

        $entries->unionAll($this->during($this->scoped('cash_register_closing_corrections'), 'occurred_at')
            ->when($method !== 'all', fn ($query) => $query->whereIn('payment_method', $this->variants($method)))
            ->selectRaw("'historical', occurred_at, id, source_type, source_id::text, reason, payment_method, null, amount"));

        return DB::query()->fromSub($entries, 'activity');
    }

    public function cashBalances(): array
    {
        $sessions = CashRegisterSession::query()->where('business_id', $this->scope->businessId)
            ->where('branch_id', $this->scope->branch->id)
            ->where('opened_at', '<', $this->range->endExclusive())
            ->where(fn ($query) => $query->whereNull('closed_at')->orWhere('closed_at', '>=', $this->range->start))
            ->limit(2)->get();
        $session = $sessions->count() === 1 ? $sessions->first() : null;
        if (! $session || $this->cashMovements()->where(fn ($query) => $query
            ->whereNull('cash_movements.cash_register_session_id')->orWhere('cash_movements.cash_register_session_id', '<>', $session->id))->exists()) {
            return [null, null];
        }

        $ledger = $this->cashLedger()->where('cash_movements.cash_register_session_id', $session->id);
        $cutoff = $this->range->endExclusive()->min(now('UTC'));
        $isOpening = "cash_movements.type in ('opening', 'open', 'apertura')";
        $totals = $ledger->where('cash_movements.created_at', '<', $cutoff)
            ->selectRaw("count(*) filter (where $isOpening) as opening_count,
                sum(cash_movements.amount) filter (where $isOpening) as opening_amount,
                sum(cash_movements.amount) filter (where cash_movements.created_at < ?
                    or ($isOpening and cash_movements.created_at = ?)) as initial,
                sum(cash_movements.amount) as final", [$this->range->start, $this->range->start])->first();
        if ((int) $totals->opening_count !== 1 || bccomp($totals->opening_amount, $session->opening_amount, 2) !== 0) {
            return [null, null];
        }

        $initial = $session->opened_at->lte($this->range->start) ? $totals->initial : null;
        $final = $session->closed_at === null || $session->closed_at->gte($cutoff) ? $totals->final : null;

        return [$initial === null ? null : (float) $initial, $final === null ? null : (float) $final];
    }

    private function cashMovements(): Builder
    {
        return $this->during($this->cashLedger(), 'cash_movements.created_at');
    }

    private function cashLedger(): Builder
    {
        return DB::table('cash_movements')->where('cash_movements.business_id', $this->scope->businessId)
            ->leftJoin('cash_register_sessions as session', fn ($join) => $join
                ->on('session.id', '=', 'cash_movements.cash_register_session_id')
                ->on('session.business_id', '=', 'cash_movements.business_id'))
            ->where(fn ($query) => $query->where('cash_movements.branch_id', $this->scope->branch->id)
                ->orWhere(fn ($historical) => $historical->whereNull('cash_movements.branch_id')->where('session.branch_id', $this->scope->branch->id)));
    }

    private function scoped(string $table): Builder
    {
        return DB::table($table)->where("$table.business_id", $this->scope->businessId)
            ->where("$table.branch_id", $this->scope->branch->id);
    }

    private function during(Builder $query, string $date): Builder
    {
        return $query->whereRaw("$date >= ? and $date < ?", [$this->range->start, $this->range->endExclusive()]);
    }

    private function variants(string $method): array
    {
        return $method === 'transfer' ? ['transfer', 'bank_transfer'] : [$method];
    }
}
