<?php

namespace App\Http\Controllers;

use App\Models\PreSale;
use App\Models\RouteDeliveryBatchPreSale;
use App\Services\Routes\RouteCommercialCorrectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RouteCommercialCorrectionController extends Controller
{
    public function store(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        return response()->json($corrections->correct($entry, $this->validateCorrection($request), $request->user())->responsePayload);
    }

    public function storeForPreSale(Request $request, PreSale $preSale, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        return response()->json($corrections->correct($preSale, $this->validateCorrection($request), $request->user())->responsePayload);
    }

    private function validateCorrection(Request $request): array
    {
        return $request->validate([
            'sale_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*' => ['required', 'array:product_id,quantity,returned_quantity,additional_origin'],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            'items.*.returned_quantity' => ['nullable', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.additional_origin' => ['nullable', 'in:branch_stock'],
        ]);
    }
}
