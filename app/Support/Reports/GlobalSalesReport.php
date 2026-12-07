<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class GlobalSalesReport
{
    private const SERIES = ['current', 'prior', 'older'];

    private const MONTHS = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
        'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    private int $year;

    private int $month;

    private int $day;

    private bool $hasMeasure = false;

    public function __construct(
        private BranchReportScope $scope,
        private ReportDateRange $range,
        private string $timezone,
        private string $currency,
        private string $businessCurrency,
        private string $metric,
        private ?string $measure,
    ) {
        [$this->year, $this->month, $this->day] = array_map('intval', explode('-', $range->dateTo));
    }

    public function build(Builder $selectedSales): array
    {
        $sales = $this->saleMonths();
        [$units, $measures] = $this->metric === 'quantity' ? $this->quantityMonths($selectedSales) : [collect(), collect()];
        $this->hasMeasure = $measures->has($this->measure);
        $years = array_combine(self::SERIES, [$this->year, $this->year - 1, $this->year - 2]);
        $totals = array_fill_keys(self::SERIES, null);
        $toDate = $totals;
        $seen = array_fill_keys(self::SERIES, 0);
        $matched = array_fill_keys(self::SERIES, 0);
        $rows = [];
        $points = [];
        foreach (self::MONTHS as $index => $name) {
            $month = $index + 1;
            $row = ['period' => $month === $this->month ? "$name · días 1–{$this->day}" : $name];
            $point = ['name' => mb_substr($name, 0, 3)];
            foreach ($years as $key => $year) {
                $salesMonth = $sales->get("$year-$month");
                $unitsMonth = $units->get("$year-$month");
                $currentFuture = $key === 'current' && $month > $this->month;
                [$full, , $hasRecords] = $this->valueFor($salesMonth, $unitsMonth);
                [$value, $status, $hasComparableRecords] = $currentFuture
                    ? [null, 'Futuro', false]
                    : $this->valueFor($salesMonth, $unitsMonth, $month === $this->month);
                $totals[$key] = $this->add($totals[$key], $full);
                if ($month <= $this->month) {
                    $toDate[$key] = $this->add($toDate[$key], $value);
                    $matched[$key] += (int) $hasComparableRecords;
                }
                $seen[$key] += (int) $hasRecords;
                $row[$key] = $value;
                $row[$key.'_status'] = $status;
                $point[$key] = $value === null ? null : (float) $value;
            }
            $rows[] = $row + $this->variations($row);
            $points[] = $point;
        }

        $annual = ['period' => 'Total anual registrado'];
        $comparable = ['period' => sprintf('Acumulado comparable al %02d/%02d', $this->day, $this->month)];
        foreach ($years as $key => $year) {
            $annual[$key] = $totals[$key];
            $annual[$key.'_status'] = $seen[$key].'/'.($key === 'current' ? $this->month : 12).' meses con registros';
            $comparable[$key] = $toDate[$key];
            $comparable[$key.'_status'] = $matched[$key].'/'.$this->month.' meses con registros';
        }
        $rows[] = $annual;
        $rows[] = $comparable + $this->variations($comparable);

        return [
            'rows' => $rows, 'points' => $points, 'years' => $years, 'measures' => $measures,
            'observed_months' => array_sum($seen), 'unknown_lines' => (int) $units->sum('unknown_lines'),
            'missing_detail' => $this->metric === 'quantity' ? (int) $sales->sum('eligible_sales') - (int) $units->sum('sales_with_lines') : null,
        ];
    }

    private function saleMonths(): Collection
    {
        $sales = CommercialReportSales::withDocument(CommercialReportSales::inPeriod($this->scope, $this->range), $this->scope->businessId)
            ->select('commercial_sales.recognized_at', 'commercial_sales.total')
            ->selectRaw(CommercialReportSales::currencyExpression().' as currency', [$this->businessCurrency]);
        $equivalent = 'calendar.month <> ? or calendar.day <= ?';

        return $this->calendarFacts($sales)->select('year', 'month')->groupBy('year', 'month')->selectRaw("count(*) as observations,
            count(*) filter (where $equivalent) as comp_observations,
            count(*) filter (where currency = ?) as eligible_sales,
            count(*) filter (where currency = ? and ($equivalent)) as comp_eligible_sales,
            sum(total) filter (where currency = ?) as amount,
            sum(total) filter (where currency = ? and ($equivalent)) as comp_amount",
            [$this->month, $this->day, $this->currency, $this->currency, $this->month, $this->day,
                $this->currency, $this->currency, $this->month, $this->day])->get()
            ->keyBy(fn ($row) => "$row->year-$row->month");
    }

    private function quantityMonths(Builder $selectedSales): array
    {
        $lines = (new ProductSalesAnalysis($selectedSales, $this->scope, $this->range))->lines();
        $equivalent = 'calendar.month <> ? or calendar.day <= ?';

        $aggregates = $this->calendarFacts($lines)->select('year', 'month', 'unit')->groupByRaw('grouping sets ((year, month), (unit))')
            ->selectRaw("count(distinct sale_id) as sales_with_lines,
            count(distinct sale_id) filter (where $equivalent) as comp_sales_with_lines,
            count(*) filter (where unit = ?) as unknown_lines,
            count(*) filter (where unit = ? and ($equivalent)) as comp_unknown_lines,
            sum(quantity) filter (where unit = ?) as quantity,
            sum(quantity) filter (where unit = ? and ($equivalent)) as comp_quantity",
            [$this->month, $this->day, ProductSalesAnalysis::UNKNOWN, ProductSalesAnalysis::UNKNOWN, $this->month, $this->day,
                $this->measure, $this->measure, $this->month, $this->day])->get();

        return [
            $aggregates->filter(fn ($row) => $row->year !== null)->keyBy(fn ($row) => "$row->year-$row->month"),
            $aggregates->pluck('unit')->filter(fn ($unit) => $unit !== null && $unit !== ProductSalesAnalysis::UNKNOWN)
                ->sort()->mapWithKeys(fn ($unit) => [$unit => ProductSalesAnalysis::measureLabel($unit)]),
        ];
    }

    private function calendarFacts(Builder $facts): Builder
    {
        $dates = DB::query()->fromSub($facts, 'facts')->select('facts.*')
            ->selectRaw("(recognized_at at time zone 'UTC' at time zone ?)::date as local_date", [$this->timezone]);
        $calendar = DB::query()->fromSub($dates, 'dates')->select('dates.*')
            ->selectRaw('extract(year from local_date)::int as year, extract(month from local_date)::int as month,
                extract(day from local_date)::int as day');

        return DB::query()->fromSub($calendar, 'calendar');
    }

    private function valueFor(?object $sale, ?object $unit, bool $comparable = false): array
    {
        $prefix = $comparable ? 'comp_' : '';
        $observations = (int) ($sale->{$prefix.'observations'} ?? 0);
        if ($observations === 0) {
            return [null, 'Sin cobertura acreditada', false];
        }
        $eligible = (int) ($sale->{$prefix.'eligible_sales'} ?? 0);
        if ($this->metric === 'quantity') {
            if ($this->measure === null) {
                return [null, 'Selecciona la medida', true];
            }
            if (! $this->hasMeasure) {
                return [null, 'Sin registros de la medida elegida', true];
            }
            $quantity = $unit->{$prefix.'quantity'} ?? null;
            $incomplete = (int) ($unit->{$prefix.'unknown_lines'} ?? 0) > 0
                || (int) ($unit->{$prefix.'sales_with_lines'} ?? 0) < $eligible;
            if ($incomplete) {
                return [$quantity === null ? null : $this->format($quantity), 'Medida sin cobertura completa', true];
            }
            $value = $quantity;
        } else {
            $value = $eligible === 0 ? null : ($this->metric === 'count' ? (string) $eligible : $sale->{$prefix.'amount'});
        }

        return [$this->format($value ?? '0'), $value === null ? 'Sin ventas registradas para el filtro' : 'Con registros', true];
    }

    private function variations(array $values): array
    {
        $changes = [];
        foreach (['current' => 'prior', 'prior' => 'older'] as $key => $base) {
            $change = $values[$key] === null || $values[$base] === null ? null : bcsub($values[$key], $values[$base], 4);
            $changes['delta_'.$key] = $change === null ? null : $this->format($change);
            $changes['pct_'.$key] = $change !== null && bccomp($values[$base], '0', 4) !== 0
                ? (string) number_format((float) bcdiv(bcmul($change, '100', 4), $values[$base], 6), 2, '.', '') : null;
        }

        return $changes;
    }

    private function add(?string $total, ?string $value): ?string
    {
        return $value === null ? $total : $this->format(bcadd($total ?? '0', $value, 4));
    }

    private function format(string $value): string
    {
        return match ($this->metric) {
            'count' => bcadd($value, '0', 0),
            'quantity' => rtrim(rtrim(bcadd($value, '0', 4), '0'), '.'),
            default => bcadd($value, '0', 2),
        };
    }
}
