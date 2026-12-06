<?php

namespace App\Services\Routes;

use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditPaymentAllocation;
use App\Models\FiscalDocumentIntent;
use App\Models\ManualBillingControl;
use App\Models\PreSale;
use App\Models\Product;
use App\Models\RouteCommercialCorrection;
use App\Models\RouteDeliveryBatch;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\RouteDeliveryCollection;
use App\Models\RouteDeliveryStop;
use App\Models\RouteExternalDeliveryReconciliationItem;
use App\Models\RoutePendingCollectionCase;
use App\Models\RoutePostConversionCollection;
use App\Models\RoutePreSaleCollection;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ManualBillingControlService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\BusinessCounter;
use App\Support\Credits;
use App\Support\IdempotencyResult;
use App\Support\IdempotencyService;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\Inventory\StockReservationService;
use App\Support\Permissions;
use App\Support\PriceLists;
use App\Support\StockAvailability;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class RouteCommercialCorrectionService
{
    public function __construct(
        private readonly StockReservationService $reservations,
        private readonly ManualBillingControlService $manualBilling,
    ) {}

    public function correct(RouteDeliveryBatchPreSale|PreSale $operation, array $data, User $actor): IdempotencyResult
    {
        $entry = $operation instanceof RouteDeliveryBatchPreSale ? $operation : null;
        $batch = $entry?->batch()->firstOrFail();
        $businessId = (int) ($batch ?? $operation)->business_id;
        $branchId = (int) ($batch ?? $operation)->branch_id;
        $preSaleId = (int) ($entry ? $entry->pre_sale_id : $operation->id);
        $this->authorize($batch ?? $operation, $actor);

        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Indica el motivo de la corrección.']);
        }
        $items = collect($data['items'])->map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => ProductQuantityPolicy::canonical($item['quantity']),
            'returned_quantity' => ProductQuantityPolicy::canonical($item['returned_quantity'] ?? 0),
            'additional_origin' => $item['additional_origin'] ?? null,
        ])->sortBy('product_id')->values()->all();
        $quote = $data['quote'] ?? null;

        return app(IdempotencyService::class)->run(
            $businessId, $branchId, $actor->id, 'route_commercial_correction', $data['idempotency_key'],
            ['pre_sale_id' => $preSaleId, 'entry_id' => $entry?->id, 'sale_id' => (int) $data['sale_id'], 'reason' => $reason, 'items' => $items,
                ...($quote === null ? [] : ['quote' => $quote])],
            fn () => $this->apply($entry, $batch, $preSaleId, (int) $data['sale_id'], collect($items)->keyBy('product_id'), $reason, $actor, $quote),
            'route_commercial_correction',
            beforeClaim: function () use ($businessId, $branchId): void {
                Credits::lockInventoryConfiguration($businessId);
                Branch::query()->where('business_id', $businessId)->where('is_active', true)
                    ->lock('for key share')->findOrFail($branchId, ['id']);
            },
        );
    }

    public function canAccess(RouteDeliveryBatch|PreSale $operation, User $actor): bool
    {
        $permissions = match ($operation instanceof RouteDeliveryBatch ? $operation->delivery_tracking_snapshot : null) {
            'external' => [Permissions::ROUTES_EXTERNAL_DELIVERY_RECONCILE_CORRECT],
            'in_app' => [Permissions::ROUTES_DELIVERY_RUNS_CORRECT],
            default => [Permissions::ROUTES_PRE_SALES_ADMIN_VIEW, Permissions::ROUTES_PRE_SALES_EDIT],
        };
        return $actor->is_active && (int) $actor->business_id === (int) $operation->business_id
            && (int) $actor->current_branch_id === (int) $operation->branch_id
            && collect($permissions)->every(fn ($permission) => Permissions::userHas($actor, $permission));
    }

    public function authorize(RouteDeliveryBatch|PreSale $operation, User $actor): void
    {
        abort_unless($this->canAccess($operation, $actor)
            && (int) BranchInventory::activeBranch((int) $operation->business_id)->id === (int) $operation->branch_id, 403);
    }

    public function assertReviewable(RouteDeliveryBatchPreSale $entry, PreSale $preSale, ?Sale $sale): void
    {
        if (! $sale || ! $entry->matchesCurrentSale($preSale)
            || (int) $preSale->customer_id !== (int) $sale->customer_id) {
            throw ValidationException::withMessages(['sale_id' => 'No hay una venta vigente consistente para esta operación.']);
        }
        $account = $sale->is_credit_sale ? CustomerCreditAccount::query()->where('business_id', $sale->business_id)
            ->where('customer_id', $sale->customer_id)->first() : null;
        $this->assertEligible($preSale, $sale, $account);
    }

    public function preview(RouteDeliveryBatchPreSale $entry, PreSale $preSale, ?Sale $sale, array $data): array
    {
        $this->assertReviewable($entry, $preSale, $sale);
        if ($sale->id !== (int) $data['sale_id']) {
            throw ValidationException::withMessages(['sale_id' => 'La venta vigente cambió. Actualiza la página.']);
        }
        [$lines, $changes] = $this->replacementLines($sale, collect($data['items'])->keyBy('product_id'), preview: true);
        $total = $this->validatedTotal($lines, $changes);
        return [
            'quote' => $this->quote($sale, $lines),
            'total' => $total,
            'discount' => bcsub($this->sumMoney($lines, 'total_before_discount'), $total, 2),
            'difference' => bcsub($total, $sale->total, 2),
            'pending_before' => $sale->total,
            'pending_after' => $total,
            'changes' => $changes,
            'lines' => collect($lines)->groupBy('product_id')->map(fn ($productLines, $productId) => [
                'product_id' => (int) $productId, 'total' => $this->sumMoney($productLines->all(), 'total'),
            ])->values(),
        ];
    }

    private function apply(?RouteDeliveryBatchPreSale $entry, ?RouteDeliveryBatch $batch, int $preSaleId, int $expectedSaleId, Collection $requested, string $reason, User $actor, ?string $quote): array
    {
        $businessId = (int) $actor->business_id;
        $branchId = (int) $actor->current_branch_id;
        $source = null;
        if ($entry) {
            RouteDeliveryBatch::query()->where('business_id', $businessId)->where('branch_id', $branchId)
                ->lockForUpdate()->findOrFail($batch->id);
            $entry = RouteDeliveryBatchPreSale::query()->where('route_delivery_batch_id', $batch->id)
                ->where('pre_sale_id', $preSaleId)->lockForUpdate()->findOrFail($entry->id);
            $source = $this->deliverySource($entry);
            if ((int) $entry->sale_id !== $expectedSaleId
                || ($source && ((int) $source->sale_id !== $expectedSaleId || (int) $source->pre_sale_id !== $preSaleId
                    || (int) $source->business_id !== $businessId || (int) $source->branch_id !== $branchId))) {
                throw ValidationException::withMessages(['sale_id' => 'La operación cambió. Consulta la venta vigente antes de corregir.']);
            }
        }

        $preSale = PreSale::query()->where('business_id', $businessId)->where('branch_id', $branchId)
            ->lockForUpdate()->findOrFail($preSaleId);
        if ($preSale->currentCommercialSaleId() !== $expectedSaleId
            || (! $entry && RouteDeliveryBatchPreSale::query()->where('pre_sale_id', $preSaleId)->exists())) {
            throw ValidationException::withMessages(['sale_id' => 'Consulta la venta vigente y corrige desde su operación de origen.']);
        }
        $saleQuery = Sale::query()->where('business_id', $businessId)->where('branch_id', $branchId)->whereKey($expectedSaleId);
        $identity = (clone $saleQuery)->firstOrFail(['id', 'customer_id', 'is_credit_sale']);
        // Cartera toma la cuenta antes de bloquear ventas para aplicar abonos.
        $account = $identity->is_credit_sale ? CustomerCreditAccount::query()->where('business_id', $businessId)
            ->where('customer_id', $identity->customer_id)->lockForUpdate()->first() : null;
        $sale = $saleQuery->lockForUpdate()->firstOrFail();
        if ((int) $sale->customer_id !== (int) $preSale->customer_id || $sale->is_credit_sale !== $identity->is_credit_sale) {
            throw ValidationException::withMessages(['sale_id' => 'La identidad comercial de la venta es inconsistente.']);
        }
        $this->assertEligible($preSale, $sale, $account);

        [$lines, $changes] = $this->replacementLines($sale, $requested);
        $subtotal = $this->sumMoney($lines, 'total_before_discount');
        $total = $this->validatedTotal($lines, $changes);
        $discount = bcsub($subtotal, $total, 2);
        if ($quote !== null && ! hash_equals($this->quote($sale, $lines), $quote)) {
            throw ValidationException::withMessages(['quote' => 'Los importes del cálculo cambiaron. Vuelve a calcular antes de confirmar.']);
        }

        AccountsReceivable::cancelSaleCharge($sale, $actor, $sale->branch_id);
        if ($sale->is_credit_sale) {
            $customer = Customer::query()->where('business_id', $businessId)->findOrFail($sale->customer_id);
            AccountsReceivable::assertCanCharge($customer, (float) $total, $branchId);
        }
        $sale->update([
            'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id,
            'cancellation_reason' => $reason,
        ]);
        $this->manualBilling->cancel($sale);

        $replacement = $sale->replicate(['business_number', 'cancelled_at', 'cancelled_by', 'cancellation_reason']);
        $replacement->fill([
            'business_number' => BusinessCounter::next((int) $sale->business_id, 'sales'),
            'status' => 'completed',
            'subtotal_before_discount' => $subtotal, 'total' => $total,
            'discount_amount' => $discount, 'discount_value' => $discount,
            'discount_type' => bccomp($discount, '0', 2) > 0 ? 'fixed' : null,
            'payment_status' => 'unpaid', 'amount_paid' => 0,
            'credit_balance' => $sale->is_credit_sale ? $total : 0, 'fel_status' => null,
        ])->save();
        $replacement->items()->createMany($lines);
        AccountsReceivable::createCharge($replacement, $actor->id);
        $this->manualBilling->capture($replacement);

        foreach ($changes as &$change) {
            $change['stock_movement_id'] = $this->moveStock($change, $sale, $replacement, $actor);
        }
        unset($change);
        $correction = RouteCommercialCorrection::query()->create([
            'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id,
            'pre_sale_id' => $preSale->id, 'entry_id' => $entry?->id,
            'superseded_sale_id' => $sale->id, 'replacement_sale_id' => $replacement->id,
            'created_by' => $actor->id, 'reason' => $reason, 'stock_changes' => $changes,
        ]);
        // These are operating references. The conversion and preparation remain historical.
        $entry?->update(['sale_id' => $replacement->id]);
        $source?->update(['sale_id' => $replacement->id]);
        if ($entry) {
            RoutePendingCollectionCase::query()->where('route_delivery_batch_pre_sale_id', $entry->id)
                ->where('sale_id', $sale->id)->whereIn('status', ['open', 'not_applicable'])->update(['sale_id' => $replacement->id]);
        }

        return ['result_id' => $correction->id, 'response_payload' => [
            'correction_id' => $correction->id, 'superseded_sale_id' => $sale->id,
            'sale_id' => $replacement->id, 'previous_total' => $sale->total, 'total' => $replacement->total,
        ]];
    }

    private function deliverySource(RouteDeliveryBatchPreSale $entry): RouteDeliveryStop|RouteExternalDeliveryReconciliationItem|null
    {
        $stop = $entry->deliveryStop()->lockForUpdate()->first();
        $external = $entry->externalDeliveryReconciliationItem()->lockForUpdate()->first();
        if ($stop && $external) {
            throw ValidationException::withMessages(['sale_id' => 'La operación tiene orígenes de entrega contradictorios.']);
        }

        return $stop ?? $external;
    }

    private function assertEligible(PreSale $preSale, Sale $sale, ?CustomerCreditAccount $account): void
    {
        if ($preSale->status !== PreSale::STATUS_CONVERTED || $sale->status !== 'completed') {
            throw ValidationException::withMessages(['sale_id' => 'La operación no tiene una venta de ruta vigente.']);
        }
        if ($sale->document_type !== 'receipt' || $sale->electronic_document_id || $sale->electronicDocument()->exists()
            || $sale->fel_uuid || $sale->fel_number || $sale->fel_series || $sale->fel_certified_at || $sale->fel_internal_reference
            // Legacy receipts can have the database default CERTIFIED in fel_status without a fiscal operation.
            || $sale->certification_status || ($sale->fel_status && $sale->fel_status !== 'CERTIFIED')
            || ManualBillingControl::query()->where('business_id', $sale->business_id)
                ->where('sale_id', $sale->id)->where('status', 'confirmed')->exists()
            || FiscalDocumentIntent::query()->where('business_id', $sale->business_id)
                ->where(fn ($query) => $query->where('finalized_sale_id', $sale->id)
                    ->orWhere('operation_payload->route_pre_sale->pre_sale_id', $preSale->id))->exists()) {
            throw ValidationException::withMessages(['sale_id' => 'La venta tiene documentación o trámite fiscal y no admite liquidación comercial.']);
        }
        if ($sale->payment_status !== 'unpaid' || bccomp($sale->amount_paid ?? '0', '0', 2) !== 0 || $sale->payments()->exists()
            || CustomerCreditPaymentAllocation::query()->where('sale_id', $sale->id)->exists()
            || RoutePreSaleCollection::query()->where('pre_sale_id', $preSale->id)->exists()
            || RouteDeliveryCollection::query()->where('sale_id', $sale->id)->exists()
            || RoutePostConversionCollection::query()->where('pre_sale_id', $preSale->id)->exists()
            || CashMovement::query()->where('business_id', $sale->business_id)->where('reference_type', 'sale')
                ->where('reference_id', $sale->id)->exists()) {
            throw ValidationException::withMessages(['sale_id' => 'La operación conserva cobros, abonos o movimientos de caja vinculados.']);
        }
        $ledger = CustomerAccountMovement::query()->where('business_id', $sale->business_id)->where('sale_id', $sale->id)->get();
        $charge = $ledger->first();
        $validCredit = $account && (int) $account->customer_id === (int) $sale->customer_id
            && $ledger->count() === 1 && $charge->type === 'charge' && $charge->direction === 'debit'
            && (int) $charge->customer_credit_account_id === (int) $account->id
            && bccomp($charge->amount, $sale->total, 2) === 0 && bccomp($sale->credit_balance ?? '0', $sale->total, 2) === 0
            && bccomp($account->current_balance, $sale->credit_balance ?? '0', 2) >= 0;
        if ($sale->is_credit_sale ? ! $validCredit : ($ledger->isNotEmpty() || bccomp($sale->credit_balance ?? '0', '0', 2) !== 0)) {
            throw ValidationException::withMessages(['sale_id' => 'El saldo de cartera de la venta requiere conciliación.']);
        }
    }

    private function replacementLines(Sale $sale, Collection $requested, bool $preview = false): array
    {
        $old = $sale->items()->orderBy('id')->when(! $preview, fn ($query) => $query->lockForUpdate())->get()->groupBy('product_id');
        $ids = $old->keys()->merge($requested->keys())->unique()->sort()->values();
        if (! $preview) {
            $this->reservations->lockStockRowsForReservation($sale->business_id, $sale->branch_id, $ids->all());
        }
        $products = Product::query()->where('business_id', $sale->business_id)->whereIn('id', $ids)->get()->keyBy('id');
        $lines = $changes = [];

        foreach ($ids as $id) {
            $product = $products->get($id);
            if (! $product) {
                throw ValidationException::withMessages(['items' => 'Un producto no pertenece a la empresa.']);
            }
            $original = $old->get($id, collect());
            $previous = $original->reduce(fn ($sum, SaleItem $line) => bcadd($sum, $line->quantity, 4), '0');
            $request = $requested->get($id, []);
            $quantity = ProductQuantityPolicy::absolute($product, $request['quantity'] ?? 0);
            $delta = bcsub($quantity, $previous, 4);
            $returned = bccomp($delta, '0', 4) < 0 ? bcsub('0', $delta, 4) : '0';
            $added = bccomp($delta, '0', 4) > 0 ? $delta : '0';
            if (! $preview && bccomp($returned, $request['returned_quantity'] ?? '0', 4) !== 0) {
                throw ValidationException::withMessages(['items' => 'Confirma la devolución física de todas las unidades retiradas por producto.']);
            }
            $remainder = $quantity;
            foreach ($original as $line) {
                if (bccomp($remainder, '0', 4) === 0) {
                    break;
                }
                $kept = bccomp($remainder, $line->quantity, 4) >= 0 ? $line->quantity : $remainder;
                $lines[] = $this->retainedLine($line, $kept);
                $remainder = bcsub($remainder, $kept, 4);
            }
            if (bccomp($added, '0', 4) > 0) {
                if (! $product->is_active || (! $preview && ($request['additional_origin'] ?? null) !== 'branch_stock')) {
                    throw ValidationException::withMessages(['items' => 'Confirma la procedencia de las unidades adicionales desde stock de la sucursal.']);
                }
                BranchInventory::ensureProductInBranch($product, $sale->branch_id);
                if (bccomp(StockAvailability::availableStockExact($product, null, $sale->branch_id), $added, 4) < 0) {
                    throw ValidationException::withMessages(['items' => 'Stock disponible insuficiente para las unidades adicionales.']);
                }
                $lines[] = $this->additionalLine($product, $added, $sale, $preview);
            }
            if (bccomp($delta, '0', 4) !== 0) {
                $changes[] = ['product_id' => $id, 'before' => $previous, 'after' => $quantity,
                    'returned' => $returned, 'added' => $added, 'additional_origin' => $request['additional_origin'] ?? null];
            }
        }

        return [$lines, $changes];
    }

    private function retainedLine(SaleItem $line, string $quantity): array
    {
        $rate = bcdiv($quantity, $line->quantity, 14);
        $originalSubtotal = $line->total_before_discount ?? bcadd($line->total, $line->discount_amount ?? '0', 2);
        $subtotal = $this->money(bcmul($originalSubtotal, $rate, 10));
        $total = $this->money(bcmul($line->total, $rate, 10));
        $cost = $this->money(bcmul($line->total_cost ?? bcmul($line->unit_cost ?? '0', $line->quantity, 8), $rate, 10));
        $discount = bcsub($subtotal, $total, 2);
        $general = $this->money(bcmul($line->general_discount_amount ?? '0', $rate, 10));
        $general = bccomp($general, $discount, 2) > 0 ? $discount : $general;

        return array_replace(Arr::only($line->getAttributes(), $line->getFillable()), [
            'quantity' => $quantity, 'total' => $total, 'total_cost' => $cost, 'profit_amount' => bcsub($total, $cost, 2),
            'total_before_discount' => $subtotal, 'total_after_discount' => $total, 'discount_amount' => $discount,
            'general_discount_amount' => $general, 'line_discount_amount' => bcsub($discount, $general, 2),
        ]);
    }

    private function additionalLine(Product $product, string $quantity, Sale $sale, bool $readOnly): array
    {
        $priceTypeId = TenantSetting::query()->where('business_id', $sale->business_id)->value('pre_sale_price_type_id');
        $price = PriceLists::priceForProduct($product, $priceTypeId ? (int) $priceTypeId : null, $sale->branch_id, readOnly: $readOnly);
        $unitPrice = $this->money((string) $price['price']);
        if (bccomp($unitPrice, '0', 2) <= 0) {
            throw ValidationException::withMessages(['items' => 'El producto adicional necesita un precio de venta válido.']);
        }
        $total = $this->money(bcmul($unitPrice, $quantity, 8));
        $unitCost = (string) ($product->cost_price ?? 0);
        $cost = $this->money(bcmul($unitCost, $quantity, 8));

        return [
            'business_id' => $sale->business_id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => $quantity, 'unit_price' => $unitPrice, 'original_price' => $unitPrice,
            'price_type_id' => $price['price_type_id'] ?? null,
            'price_source' => PriceLists::SOURCE_PRICE_LIST, 'manual_price' => false,
            'unit_cost' => $this->money($unitCost), 'total_cost' => $cost,
            'profit_amount' => bcsub($total, $cost, 2), 'total' => $total, 'discount_amount' => 0,
            'total_before_discount' => $total, 'total_after_discount' => $total,
        ];
    }

    private function moveStock(array $change, Sale $sale, Sale $replacement, User $actor): int
    {
        $product = Product::query()->where('business_id', $sale->business_id)->findOrFail($change['product_id']);
        $returning = bccomp($change['returned'], '0', 4) > 0;
        [$previous, $current] = $returning
            ? BranchInventory::increase($product, $sale->branch_id, $change['returned'])
            : BranchInventory::decrease($product, $sale->branch_id, $change['added']);

        return StockMovement::query()->create([
            'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'product_id' => $product->id,
            'type' => $returning ? 'sale_cancel' : 'sale',
            'quantity' => $returning ? $change['returned'] : '-'.$change['added'],
            'previous_stock' => $previous, 'new_stock' => $current,
            'note' => 'Corrección de ruta: '.format_sale_number($sale).' → '.format_sale_number($replacement),
            'created_by' => $actor->id,
        ])->id;
    }

    private function sumMoney(array $lines, string $key): string
    {
        return array_reduce($lines, fn ($sum, array $line) => bcadd($sum, $line[$key], 2), '0.00');
    }

    private function validatedTotal(array $lines, array $changes): string
    {
        $total = $this->sumMoney($lines, 'total');
        if ($changes === [] || bccomp($total, '0', 2) <= 0) {
            throw ValidationException::withMessages(['items' => 'Indica una entrega con cambios y un total mayor que cero.']);
        }
        return $total;
    }

    private function quote(Sale $sale, array $lines): string
    {
        $values = array_map(fn (array $line) => Arr::only($line, ['product_id', 'quantity', 'unit_price',
            'discount_amount', 'total', 'total_cost']), $lines);

        return hash('sha256', json_encode([$sale->id, $values], JSON_THROW_ON_ERROR));
    }

    private function money(string $amount): string
    {
        return bcadd($amount, '0.005', 2);
    }
}
