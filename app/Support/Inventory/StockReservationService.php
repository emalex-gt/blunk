<?php

namespace App\Support\Inventory;

use App\Models\Branch;
use App\Models\Business;
use App\Models\PreSale;
use App\Models\PreSaleItem;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\StockReservation;
use App\Support\StockAvailability;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StockReservationService
{
    public const SOURCE_PRE_SALE = 'pre_sale';

    public function reservePreSaleItem(PreSaleItem $item): StockReservation
    {
        $preSale = $item->preSale()->firstOrFail();

        $reservation = StockReservation::query()->updateOrCreate(
            [
                'business_id' => $item->business_id,
                'source_type' => self::SOURCE_PRE_SALE,
                'source_id' => $preSale->id,
                'source_item_id' => $item->id,
            ],
            [
                'branch_id' => $preSale->branch_id,
                'warehouse_id' => null,
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
                'status' => 'active',
                'created_by' => auth()->id(),
                'released_at' => null,
                'consumed_at' => null,
                'cancelled_at' => null,
            ],
        );

        $reservation->touch();

        return $reservation;
    }

    public function syncPreSaleReservations(PreSale $preSale): void
    {
        $preSale->loadMissing('items');
        $itemIds = $preSale->items->pluck('id')->filter()->values()->all();

        foreach ($preSale->items as $item) {
            $this->reservePreSaleItem($item);
        }

        StockReservation::query()
            ->where('business_id', $preSale->business_id)
            ->where('source_type', self::SOURCE_PRE_SALE)
            ->where('source_id', $preSale->id)
            ->where('status', 'active')
            ->when($itemIds !== [], fn ($query) => $query->whereNotIn('source_item_id', $itemIds))
            ->when($itemIds === [], fn ($query) => $query)
            ->update([
                'status' => 'released',
                'released_at' => now(),
            ]);
    }

    public function releasePreSaleReservations(PreSale $preSale): void
    {
        StockReservation::query()
            ->where('business_id', $preSale->business_id)
            ->where('source_type', self::SOURCE_PRE_SALE)
            ->where('source_id', $preSale->id)
            ->where('status', 'active')
            ->update([
                'status' => 'released',
                'released_at' => now(),
            ]);
    }

    /** Release only the reservation belonging to one mutable draft line. */
    public function releasePreSaleItemReservations(PreSaleItem $item): void
    {
        StockReservation::query()
            ->where('business_id', $item->business_id)
            ->where('source_type', self::SOURCE_PRE_SALE)
            ->where('source_item_id', $item->id)
            ->where('status', 'active')
            ->update([
                'status' => 'released',
                'released_at' => now(),
            ]);
    }

    public function syncPreSaleItemPickedReservation(PreSaleItem $item, string|int $pickedQuantity): void
    {
        $preSale = $item->preSale()->firstOrFail();
        $pickedQuantity = ProductQuantityPolicy::absolute($item->product()->firstOrFail(), $pickedQuantity);

        $reservations = StockReservation::query()
            ->where('business_id', $item->business_id)
            ->where('branch_id', $preSale->branch_id)
            ->where('source_type', self::SOURCE_PRE_SALE)
            ->where('source_id', $preSale->id)
            ->where('source_item_id', $item->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $reservedQuantity = $reservations->reduce(
            fn (string $total, StockReservation $reservation): string => bcadd($total, (string) $reservation->quantity, ProductQuantityPolicy::SCALE),
            '0',
        );

        if (bccomp($pickedQuantity, $reservedQuantity, ProductQuantityPolicy::SCALE) > 0) {
            throw ValidationException::withMessages([
                'items' => 'La reserva de stock cambió. Actualiza la página e intenta de nuevo.',
            ]);
        }

        if (bccomp($pickedQuantity, '0', ProductQuantityPolicy::SCALE) <= 0) {
            $reservations->each->update([
                'status' => 'released',
                'released_at' => now(),
            ]);

            return;
        }

        $remaining = $pickedQuantity;

        foreach ($reservations as $reservation) {
            $reservationQuantity = ProductQuantityPolicy::canonical($reservation->quantity);

            if (bccomp($remaining, '0', ProductQuantityPolicy::SCALE) <= 0) {
                $reservation->update([
                    'status' => 'released',
                    'released_at' => now(),
                ]);

                continue;
            }

            if (bccomp($reservationQuantity, $remaining, ProductQuantityPolicy::SCALE) > 0) {
                $reservation->update(['quantity' => $remaining]);
                $remaining = '0';

                continue;
            }

            $remaining = bcsub($remaining, $reservationQuantity, ProductQuantityPolicy::SCALE);
        }
    }

    public function activeReservedQuantity(Business|int $business, Branch|int $branch, Product|int $product): float
    {
        $businessId = $business instanceof Business ? (int) $business->id : (int) $business;
        $branchId = $branch instanceof Branch ? (int) $branch->id : (int) $branch;
        $productId = $product instanceof Product ? (int) $product->id : (int) $product;

        return (float) StockReservation::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->where('status', 'active')
            ->sum('quantity');
    }

    public function activeReservedQuantityForProducts(int $businessId, int $branchId, array $productIds): Collection
    {
        if ($productIds === []) {
            return collect();
        }

        return StockReservation::query()
            ->selectRaw('product_id, SUM(quantity) as reserved')
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('status', 'active')
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->pluck('reserved', 'product_id')
            ->map(fn ($quantity) => (float) $quantity);
    }

    public function lockStockRowsForReservation(int $businessId, int $branchId, array $productIds): void
    {
        $productIds = collect($productIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($productIds === []) {
            return;
        }

        // Match sales and inventory movements: product rows precede branch stock rows.
        Product::query()
            ->where('business_id', $businessId)
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'business_id', 'stock'])
            ->each(function (Product $product) use ($branchId) {
                ProductBranchStock::query()->firstOrCreate(
                    [
                        'business_id' => $product->business_id,
                        'branch_id' => $branchId,
                        'product_id' => $product->id,
                    ],
                    ['stock' => 0],
                );
            });

        ProductBranchStock::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get(['id']);
    }

    public function assertAvailableForReservation(
        Business|int $business,
        Branch|int $branch,
        Product $product,
        string|int $qty,
        ?int $ignorePreSaleItemId = null,
    ): void {
        $businessId = $business instanceof Business ? (int) $business->id : (int) $business;
        $branchId = $branch instanceof Branch ? (int) $branch->id : (int) $branch;

        if (StockPolicy::allowsNegativeStockForBusinessId($businessId)) {
            return;
        }

        $requested = ProductQuantityPolicy::positive($product, $qty);
        $available = StockAvailability::availableStockExact($product, null, $branchId);

        if ($ignorePreSaleItemId) {
            $ownReservation = StockReservation::query()
                ->join('pre_sales', function ($join) {
                    $join->on('pre_sales.id', '=', 'stock_reservations.source_id')
                        ->whereColumn('pre_sales.business_id', 'stock_reservations.business_id')
                        ->whereColumn('pre_sales.branch_id', 'stock_reservations.branch_id');
                })
                ->where('stock_reservations.business_id', $businessId)
                ->where('stock_reservations.branch_id', $branchId)
                ->where('stock_reservations.product_id', $product->id)
                ->where('stock_reservations.source_type', self::SOURCE_PRE_SALE)
                ->where('stock_reservations.source_item_id', $ignorePreSaleItemId)
                ->where('stock_reservations.status', 'active');
            DraftReservationLease::applyEffectivePreSaleReservationLease($ownReservation);
            $available = bcadd(
                $available,
                (string) $ownReservation->sum('stock_reservations.quantity'),
                ProductQuantityPolicy::SCALE,
            );
        }

        if (bccomp($available, $requested, ProductQuantityPolicy::SCALE) < 0) {
            throw ValidationException::withMessages([
                'items' => 'No hay suficiente stock disponible.',
            ]);
        }
    }
}
