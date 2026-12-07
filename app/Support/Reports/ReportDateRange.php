<?php

namespace App\Support\Reports;

use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReportDateRange
{
    public function __construct(
        public readonly Carbon $start,
        public readonly Carbon $end,
        public readonly string $dateFrom,
        public readonly string $dateTo,
    ) {
    }

    public function endExclusive(): Carbon
    {
        return $this->end->copy()->addSecond()->startOfSecond();
    }

    public static function monthToDate(Request $request, ?Business $business): self
    {
        $timezone = tenantTimezone($business);
        $today = now($timezone);

        return self::fromRequest(
            $request,
            $business,
            $today->copy()->startOfMonth()->toDateString(),
            $today->toDateString(),
        );
    }

    public static function daily(Request $request, ?Business $business): self
    {
        $timezone = tenantTimezone($business);
        $date = self::validatedDates($request, ['date'])['date'] ?? now($timezone)->toDateString();

        return self::fromLocalDates($date, $date, $timezone, strict: true);
    }

    public static function threeCalendarYearsForMonthlyAggregation(?Business $business): self
    {
        $today = now(tenantTimezone($business));
        $start = $today->copy()->startOfYear()->subYears(2);

        return new self($start->copy()->utc(), $today->copy()->endOfDay()->utc(), $start->toDateString(), $today->toDateString());
    }

    public static function forReport(
        Request $request,
        ?Business $business,
        ?string $defaultFrom = null,
        ?string $defaultTo = null,
        string $fromField = 'date_from',
        string $toField = 'date_to',
    ): self
    {
        $timezone = tenantTimezone($business);
        $today = now($timezone);
        $dates = self::validatedDates($request, [$fromField, $toField]);

        return self::fromLocalDates(
            $dates[$fromField] ?? $defaultFrom ?? $today->copy()->startOfMonth()->toDateString(),
            $dates[$toField] ?? $defaultTo ?? $today->toDateString(),
            $timezone,
            strict: true,
            fromField: $fromField,
            toField: $toField,
        );
    }

    public static function fromRequest(Request $request, ?Business $business, string $defaultFrom, string $defaultTo): self
    {
        $timezone = tenantTimezone($business);
        $dateFrom = Carbon::parse((string) $request->query('date_from', $defaultFrom), $timezone)->toDateString();
        $dateTo = Carbon::parse((string) $request->query('date_to', $defaultTo), $timezone)->toDateString();

        return self::fromLocalDates($dateFrom, $dateTo, $timezone, strict: false);
    }

    private static function validatedDates(Request $request, array $fields): array
    {
        return Validator::make($request->query(), array_fill_keys($fields, ['nullable', 'date_format:Y-m-d']), [
            'date_format' => 'Ingresa una fecha válida en formato AAAA-MM-DD.',
        ])->validate();
    }

    private static function fromLocalDates(
        string $dateFrom,
        string $dateTo,
        string $timezone,
        bool $strict,
        string $fromField = 'date_from',
        string $toField = 'date_to',
    ): self
    {
        $startLocal = Carbon::parse($dateFrom, $timezone)->startOfDay();
        $endLocal = Carbon::parse($dateTo, $timezone)->endOfDay();

        if ($endLocal->lt($startLocal)) {
            if ($strict) {
                throw ValidationException::withMessages([
                    $toField => 'La fecha Hasta debe ser igual o posterior a la fecha Desde.',
                ]);
            }

            [$startLocal, $endLocal] = [$endLocal->copy()->startOfDay(), $startLocal->copy()->endOfDay()];
            [$dateFrom, $dateTo] = [$startLocal->toDateString(), $endLocal->toDateString()];
        }

        if ($startLocal->copy()->addMonthsNoOverflow(3)->endOfDay()->lt($endLocal)
            || (! $strict && $startLocal->diffInMonths($endLocal) > 3)) {
            throw ValidationException::withMessages([
                $fromField => 'El rango máximo permitido es de 3 meses.',
                $toField => 'El rango máximo permitido es de 3 meses.',
            ]);
        }

        return new self($startLocal->utc(), $endLocal->utc(), $dateFrom, $dateTo);
    }
}
