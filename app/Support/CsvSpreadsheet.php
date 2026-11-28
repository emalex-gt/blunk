<?php

namespace App\Support;

final class CsvSpreadsheet
{
    public static function safeCell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^(?:[\p{Z}\s\x{FEFF}]*[=+@－＋＝＠-]|[\t\r\n])/u', $value)) {
            return "'".$value;
        }

        return $value;
    }
}
