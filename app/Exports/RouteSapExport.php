<?php

namespace App\Exports;

use App\Services\Routes\RouteSapReport;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date;

final class RouteSapExport extends DefaultValueBinder implements FromGenerator, WithHeadings, WithStrictNullComparison, WithCustomValueBinder, WithEvents
{
    public function __construct(
        private readonly Collection $rows,
        private readonly string $timezone,
        private readonly string $currency,
    ) {}

    public function headings(): array
    {
        return RouteSapReport::headings($this->currency);
    }

    public function generator(): Generator
    {
        foreach ($this->rows as $index => $row) {
            $cells = RouteSapReport::cells($row, $index + 1, $this->timezone);
            $cells[3] = Date::dateTimeToExcel(CarbonImmutable::createFromFormat('!d/m/Y', $cells[3], 'UTC'));
            foreach ([5, 7, 9, 10] as $column) {
                $cells[$column] = $cells[$column] === null ? null : (float) $cells[$column];
            }

            yield $cells;
        }
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            // Preserve leading zeros and treat user-entered names and codes as text.
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => static function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $last = $sheet->getHighestDataRow();
                $sheet->freezePane('A2');
                $sheet->setAutoFilter("A1:R{$last}");
                $sheet->getStyle('A1:R1')->getFont()->setBold(true);
                $sheet->getStyle('A1:R1')->getFill()->setFillType('solid')->getStartColor()->setRGB('FDE9DA');
                foreach (['A' => 7, 'B' => 23, 'C' => 23, 'D' => 15, 'E' => 16, 'F' => 12, 'G' => 15, 'H' => 12,
                    'I' => 34, 'J' => 13, 'K' => 13, 'L' => 16, 'M' => 22, 'N' => 24, 'O' => 17, 'P' => 28, 'Q' => 21, 'R' => 21] as $column => $width) {
                    $sheet->getColumnDimension($column)->setWidth($width);
                }
                if ($last > 1) {
                    foreach (['D' => 'dd/mm/yyyy', 'F' => '0.####', 'H' => '0.00', 'J' => '#,##0.00', 'K' => '#,##0.00'] as $column => $format) {
                        $sheet->getStyle("{$column}2:{$column}{$last}")->getNumberFormat()->setFormatCode($format);
                    }
                }
            },
        ];
    }
}
