<?php

namespace App\Support\Reports;

use App\Models\PaymentConfirmationEvent;
use App\Services\PaymentConfirmationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PaymentConfirmationReport
{
    public const TYPES = [
        'sale' => 'Venta', 'purchase' => 'Compra',
        'customer_payment' => 'Abono de cliente', 'supplier_payment' => 'Pago a proveedor',
    ];

    public const STATUSES = [
        'pending' => 'Pendiente', 'confirmed' => 'Confirmado',
        'observed' => 'Observado', 'cancelled' => 'Anulado',
    ];

    public function __construct(private PaymentConfirmationService $confirmations) {}

    public function query(Request $request, ReportDateRange $range): array
    {
        [$records, $filters, $branches] = $this->confirmations->filterRecords($request);
        $basis = $request->validate(['date_basis' => ['nullable', Rule::in(['registered', 'confirmed'])]])['date_basis'] ?? 'registered';
        abort_if(isset($filters['branch_id']) && ! $branches->contains('id', (int) $filters['branch_id']), 403);

        if (isset($filters['status'])) {
            $records->where('payment_confirmations.status', $filters['status']);
        }
        if ($basis === 'registered') {
            $records->where(fn (Builder $query) => $this->within($query, 'registered_at', 'registered_on', $range));
        }

        $events = PaymentConfirmationEvent::query()->where('to_status', 'confirmed')
            ->whereIn('payment_confirmation_id', (clone $records)->select('payment_confirmations.id'))
            ->where(fn (Builder $query) => $this->within($query, 'occurred_at', 'occurred_on', $range))
            ->groupBy('payment_confirmation_id')
            ->selectRaw('payment_confirmation_id, count(*) as event_count,
                max(occurred_at) as latest_event_at, max(occurred_on) filter (where occurred_at is null) as latest_event_on');

        $records->leftJoinSub($events, 'confirmation_events', 'confirmation_events.payment_confirmation_id', '=', 'payment_confirmations.id');
        $confirmedInPeriod = '(confirmation_events.event_count is not null
            or (confirmed_at >= ? and confirmed_at < ?)
            or (confirmed_at is null and confirmed_on between ? and ?))';
        $bounds = [$range->start, $range->end->copy()->addSecond()->startOfSecond(), $range->dateFrom, $range->dateTo];

        if ($basis === 'confirmed') {
            $records->whereRaw($confirmedInPeriod, $bounds);
        }

        $groups = (clone $records)->toBase()->selectRaw("currency, grouping(currency) as overall, sum(amount) as amount,
            coalesce(sum(confirmation_events.event_count), 0) as events,
            count(distinct (operation_type, operation_id)) filter (where $confirmedInPeriod) as documents", $bounds)
            ->groupByRaw('grouping sets ((currency), ())')->orderBy('overall')->orderBy('currency')->get();
        $overall = $groups->pop();

        $summary = [
            ['label' => 'Documentos únicos confirmados en el período', 'value' => (int) $overall->documents],
            ['label' => 'Eventos de confirmación en el período', 'value' => (int) $overall->events],
            ...$groups->map(fn ($row) => [
                'label' => 'Importe de registros · '.$row->currency,
                'value' => $row->amount.' '.$row->currency,
            ]),
        ];

        return [$records, $filters + ['date_basis' => $basis], $branches, $summary];
    }

    private function within(Builder $query, string $timestamp, string $date, ReportDateRange $range): Builder
    {
        return $query->where($timestamp, '>=', $range->start)
            ->where($timestamp, '<', $range->end->copy()->addSecond()->startOfSecond())
            ->orWhere(fn (Builder $dateOnly) => $dateOnly->whereNull($timestamp)
                ->whereBetween($date, [$range->dateFrom, $range->dateTo]));
    }
}
