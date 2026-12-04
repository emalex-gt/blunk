<?php

namespace App\Services\Routes;

use App\Models\PreSale;
use App\Support\Inventory\ProductQuantityPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class RouteSapReport
{
    private const ORDER_DATE = 'COALESCE(orders.submitted_at, orders.created_at)';

    public static function headings(string $currency): array
    {
        return ['No.', 'Proveedor', 'Casa', 'Fechapedido', 'Cod Prod', 'Cantidad', 'Presentacion', 'Tot Fard',
            'Producto', 'Precio', $currency === 'GTQ' ? 'Total Q' : "Total {$currency}", 'Numero Pedido',
            'Ruta', 'Vendedor', 'Codigo Cliente', 'Cliente', 'Municipio', 'Departamento'];
    }

    /** @param list<int> $authorizedBranches */
    public function rows(int $businessId, array $authorizedBranches, ?int $branchId, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        $base = DB::table('pre_sales as orders')
            ->join('pre_sale_items as line', fn ($join) => $join->on('line.pre_sale_id', '=', 'orders.id')
                ->on('line.business_id', '=', 'orders.business_id'))
            ->where('orders.business_id', $businessId)
            ->whereIn('orders.branch_id', $branchId === null ? $authorizedBranches : [$branchId])
            ->whereIn('orders.status', [
                PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING, PreSale::STATUS_PICKED, PreSale::STATUS_CONVERTED,
            ])->whereNull('orders.cancelled_at')
            ->whereRaw(self::ORDER_DATE.' >= ? AND '.self::ORDER_DATE.' < ?', [$start, $end]);

        $latestPurchase = DB::table('purchase_items as bought')
            ->join('purchases as purchase', fn ($join) => $join->on('purchase.id', '=', 'bought.purchase_id')
                ->on('purchase.business_id', '=', 'bought.business_id'))
            ->leftJoin('suppliers as supplier', fn ($join) => $join->on('supplier.id', '=', 'purchase.supplier_id')
                ->on('supplier.business_id', '=', 'purchase.business_id'))
            ->where('purchase.business_id', $businessId)->whereIn('purchase.branch_id', $authorizedBranches)
            ->where('purchase.status', 'completed')->whereNull('purchase.cancelled_at')->whereNotNull('purchase.created_at')
            ->where('bought.quantity', '>', 0)
            ->whereIn('bought.product_id', (clone $base)->distinct()->select('line.product_id'))
            ->selectRaw('DISTINCT ON (bought.product_id) bought.product_id, supplier.id AS supplier_id, supplier.name AS supplier_name')
            ->orderBy('bought.product_id')->orderByDesc('purchase.created_at')->orderByDesc('purchase.id')->orderByDesc('bought.id');

        $historicalOrder = DB::table('route_preparation_batch_pre_sales as member')
            ->join('route_preparation_batches as batch', 'batch.id', '=', 'member.route_preparation_batch_id')
            ->crossJoin(DB::raw("LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(batch.document_snapshot->'orders') = 'array'
                THEN batch.document_snapshot->'orders' ELSE '[]'::jsonb END) AS historic(entry)"))
            ->whereColumn('member.pre_sale_id', 'orders.id')
            ->whereColumn('batch.business_id', 'orders.business_id')->whereColumn('batch.branch_id', 'orders.branch_id')
            ->whereRaw("batch.document_snapshot->>'version' = ? AND historic.entry->>'pre_sale_id' = orders.id::text", [(string) RoutePreparationDocumentSnapshot::VERSION])
            ->selectRaw("historic.entry AS data, batch.document_snapshot#>>'{batch,zone,name}' AS zone")
            ->orderBy('batch.id')->limit(1);

        $historicalProduct = DB::query()->fromRaw("jsonb_array_elements(CASE WHEN jsonb_typeof(historical.data->'lines') = 'array'
                THEN historical.data->'lines' ELSE '[]'::jsonb END) WITH ORDINALITY AS item(data, position)")
            ->whereRaw("item.data->>'pre_sale_item_id' = line.id::text OR
                (item.data->>'pre_sale_item_id' IS NULL AND item.data#>>'{product,id}' = line.product_id::text)")
            ->selectRaw("item.data#>>'{product,name}' AS name, item.data#>>'{product,code}' AS code")
            ->orderBy('item.position')->limit(1);

        $data = $base->leftJoinSub($latestPurchase, 'latest_purchase', 'latest_purchase.product_id', '=', 'line.product_id')
            ->leftJoin('products as product', fn ($join) => $join->on('product.id', '=', 'line.product_id')
                ->on('product.business_id', '=', 'orders.business_id'))
            ->leftJoin('customers as customer', fn ($join) => $join->on('customer.id', '=', 'orders.customer_id')
                ->on('customer.business_id', '=', 'orders.business_id'))
            ->leftJoin('route_zones as zone', fn ($join) => $join->on('zone.id', '=', 'orders.route_zone_id')
                ->on('zone.business_id', '=', 'orders.business_id')->on('zone.branch_id', '=', 'orders.branch_id'))
            ->leftJoin('users as seller', fn ($join) => $join->on('seller.id', '=', 'orders.seller_id')
                ->on('seller.business_id', '=', 'orders.business_id'))
            ->leftJoin('sales as converted_sale', fn ($join) => $join->on('converted_sale.id', '=', 'orders.converted_sale_id')
                ->on('converted_sale.business_id', '=', 'orders.business_id')->on('converted_sale.branch_id', '=', 'orders.branch_id'))
            ->leftJoinLateral($historicalOrder, 'historical')
            ->leftJoinLateral($historicalProduct, 'historical_product')
            ->select(['line.id as line_id', 'orders.id as order_id', 'orders.customer_id', 'latest_purchase.supplier_id',
                'line.quantity', 'line.unit_price', 'line.total'])
            ->selectRaw(self::ORDER_DATE.' AS ordered_at')
            ->selectRaw("COALESCE(latest_purchase.supplier_name, 'Sin proveedor') AS supplier_name,
                COALESCE(historical_product.code, product.code) AS product_code,
                COALESCE(historical_product.name, product.name) AS product_name,
                COALESCE(historical.zone, zone.name) AS route_name,
                COALESCE(historical.data#>>'{seller,name}', seller.name) AS seller_name,
                COALESCE(NULLIF(historical.data#>>'{customer,commercial_name}', ''), historical.data#>>'{customer,name}',
                    converted_sale.customer_name, NULLIF(customer.commercial_name, ''), customer.name) AS customer_name,
                COALESCE(historical.data#>>'{customer,municipality}', converted_sale.customer_municipality, customer.municipality) AS municipality,
                COALESCE(historical.data#>>'{customer,department}', converted_sale.customer_department, customer.department) AS department");

        return DB::query()->fromSub($data, 'sap');
    }

    public function ordered(Builder $query): Builder
    {
        return $query->orderBy('supplier_name')->orderBy('route_name')->orderBy('seller_name')->orderBy('customer_name')
            ->orderBy('ordered_at')->orderBy('order_id')->orderBy('line_id');
    }

    public static function cells(object $row, int $number, string $timezone): array
    {
        return [
            $number, $row->supplier_name, $row->supplier_name,
            CarbonImmutable::parse($row->ordered_at, 'UTC')->setTimezone($timezone)->format('d/m/Y'),
            $row->product_code, ProductQuantityPolicy::signed((string) $row->quantity), 'UNIDADES', '0.00',
            $row->product_name, $row->unit_price, $row->total, (string) $row->order_id, $row->route_name, $row->seller_name,
            $row->customer_id === null ? null : (string) $row->customer_id, $row->customer_name, $row->municipality, $row->department,
        ];
    }
}
