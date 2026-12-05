<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PosReservationInvoiceContext
{
    public static function start(Request $request, int $businessId, int $branchId, array $lineIds): string
    {
        $id = (string) Str::uuid();
        $request->session()->put(self::key($request, $businessId, $branchId), ['id' => $id, 'line_ids' => $lineIds]);

        return $id;
    }

    public static function current(Request $request, int $businessId, int $branchId): ?array
    {
        return $request->session()->get(self::key($request, $businessId, $branchId));
    }

    public static function clear(Request $request, int $businessId, int $branchId, string $id): void
    {
        if ((self::current($request, $businessId, $branchId)['id'] ?? null) === $id) {
            $request->session()->forget([self::key($request, $businessId, $branchId), 'credit_invoice_line_ids']);
        }
    }

    private static function key(Request $request, int $businessId, int $branchId): string
    {
        return "pos_reservation_invoice.{$businessId}.{$branchId}.{$request->user()->id}";
    }
}
