<?php

namespace App\Services\Credits;

use App\Models\CreditReceiptLine;
use App\Models\FiscalDocumentIntent;
use App\Models\StockReservation;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Support\Inventory\ProductQuantityPolicy;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a reservation line unavailable while a fiscal intent can still become
 * a local sale. The intent payload is the durable hold; no external call is
 * made while the row locks are held.
 */
final class CreditReservationFiscalHoldService
{
    private const ACTIVE_STATUSES = [
        FiscalDocumentIntent::PENDING,
        FiscalDocumentIntent::UNKNOWN,
        FiscalDocumentIntent::CERTIFIED,
        FiscalDocumentIntent::RETRYABLE,
    ];

    /** @param array<int, array<string, mixed>> $planLines */
    public function assertAvailable(int $businessId, int $branchId, array $planLines, string $errorKey = 'items'): void
    {
        $lineIds = collect($planLines)
            ->pluck('credit_line_id')
            ->filter(fn (mixed $id): bool => is_int($id) || ctype_digit((string) $id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($lineIds === []) {
            return;
        }

        // Lock the stable reservation rows before looking for active durable
        // holds. A concurrent creator therefore observes the intent committed
        // by the previous holder instead of preparing the same quantity twice.
        CreditReceiptLine::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        $active = FiscalDocumentIntent::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('operation_type', 'sale')
            ->whereIn('status', self::ACTIVE_STATUSES)
            // Do not lock intent rows here: fiscal finalization locks the
            // intent first and then the reservation lines. Holding reservation
            // locks while waiting for an intent row creates an inverted lock
            // order and can deadlock. Committed states are sufficient for this
            // conservative check because intent creation locks the same lines.
            ->get(['id', 'operation_payload']);

        foreach ($active as $intent) {
            if (array_intersect(self::lineIds($intent->operation_payload), $lineIds) !== []) {
                throw ValidationException::withMessages([
                    $errorKey => $errorKey === 'items'
                        ? 'La reserva ya tiene una factura FEL en verificación o finalización. No se puede facturar nuevamente hasta resolverla.'
                        : 'La reserva tiene una factura FEL en verificación o finalización. Resuélvela antes de modificar la reserva.',
                ]);
            }
        }
    }

    /** The exclusive configuration lock covers all commercial writers for this tenant. */
    public function moveOverlappingStockToCreditReservations(int $businessId): void
    {
        $intents = FiscalDocumentIntent::query()->where('business_id', $businessId)
            ->where('operation_type', 'sale')->whereIn('status', self::ACTIVE_STATUSES)
            ->whereDoesntHave('finalizedSale', fn ($sale) => $sale->where('status', 'completed'))
            ->orderBy('id')->get(['id', 'business_id', 'branch_id', 'operation_payload']);
        $lineIds = $intents->flatMap(fn (FiscalDocumentIntent $intent) => self::lineIds($intent->operation_payload))->unique();
        if ($lineIds->isEmpty()) {
            return;
        }

        $lines = CreditReceiptLine::query()->openForStockReservation($businessId)->whereKey($lineIds->all())
            ->with('receipt:id,customer_id')->get(['id', 'branch_id', 'product_id', 'credit_receipt_id', 'qty_pending'])->keyBy('id');
        $remainingByLine = $lines->pluck('qty_pending', 'id')->all();

        foreach ($intents as $intent) {
            if (self::lineIds($intent->operation_payload) === []) {
                continue;
            }

            try {
                $items = app(FiscalDocumentIntentService::class)->stockItemsWithCreditAssociations($intent);
            } catch (\RuntimeException|ValidationException|\TypeError) {
                // Leave holds intact when the historical linkage cannot be verified.
                continue;
            }

            $saleCustomer = (int) data_get($intent->operation_payload, 'sale.customer_id');
            $requestedByProduct = [];
            $coveredByProduct = [];
            foreach ($items as $item) {
                $productId = $item['product_id'];
                $requestedByProduct[$productId] = ProductQuantityPolicy::add($requestedByProduct[$productId] ?? '0', $item['quantity']);
                $lineId = $item['credit_line_id'];
                $line = $lines->get($lineId);
                if (! $line || (int) $line->branch_id !== (int) $intent->branch_id
                    || (int) $line->product_id !== $productId || (int) $line->receipt->customer_id !== $saleCustomer) {
                    continue;
                }

                $covered = ProductQuantityPolicy::minimum($remainingByLine[$lineId], $item['credit_quantity']);
                $remainingByLine[$lineId] = ProductQuantityPolicy::subtract($remainingByLine[$lineId], $covered);
                $coveredByProduct[$productId] = ProductQuantityPolicy::add($coveredByProduct[$productId] ?? '0', $covered);
            }

            $this->removeOverlappingStock($intent, $requestedByProduct, array_filter($coveredByProduct, fn ($quantity) => $quantity !== '0'));
        }
    }

    private function removeOverlappingStock(FiscalDocumentIntent $intent, array $requestedByProduct, array $coveredByProduct): void
    {
        if ($coveredByProduct === []) {
            return;
        }

        $holdsByProduct = StockReservation::query()->where('business_id', $intent->business_id)
            ->where('branch_id', $intent->branch_id)->where('source_type', 'fiscal_document_intent')
            ->where('source_id', $intent->id)->where('status', 'active')
            ->whereIn('product_id', array_keys($coveredByProduct))->orderBy('id')->lockForUpdate()->get()->groupBy('product_id');

        foreach ($holdsByProduct as $productId => $holds) {
            $covered = $coveredByProduct[$productId];
            $independent = ProductQuantityPolicy::subtract($requestedByProduct[$productId], $covered);
            $held = $holds->reduce(fn (string $total, StockReservation $hold): string => ProductQuantityPolicy::add($total, $hold->quantity), '0');
            // A previously incremental hold may already contain only the independent portion.
            $overlap = ProductQuantityPolicy::minimum($covered, ProductQuantityPolicy::maximum('0', ProductQuantityPolicy::subtract($held, $independent)));

            foreach ($holds as $hold) {
                if ($overlap === '0') {
                    break;
                }

                $transferred = ProductQuantityPolicy::minimum($overlap, $hold->quantity);
                $remaining = ProductQuantityPolicy::subtract($hold->quantity, $transferred);
                $overlap = ProductQuantityPolicy::subtract($overlap, $transferred);
                $hold->update($remaining === '0'
                    ? ['status' => 'released', 'released_at' => now()]
                    : ['quantity' => $remaining]);
            }
        }
    }

    public static function canWriteAllocations(string $operationType, mixed $payload): bool
    {
        return ! in_array($operationType, ['certify_existing_sale', 'route_pre_sale_invoice'], true)
            && self::lineIds($payload) !== [];
    }

    /** @return list<int> */
    public static function lineIds(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        // Both invoice plan versions retain the same line identity. A hold
        // protects quantities independently of either monetary dimension.
        return collect(data_get($payload, 'credit_reservation_invoice_plan.lines', []))
            ->pluck('credit_line_id')
            ->merge((array) data_get($payload, 'credit_line_ids', []))
            ->merge(collect(data_get($payload, 'credit_line_associations.by_item_index', []))
                ->map(fn (mixed $entry) => is_array($entry) ? ($entry['credit_line_id'] ?? null) : $entry))
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
