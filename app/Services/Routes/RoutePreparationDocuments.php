<?php

namespace App\Services\Routes;

use App\Models\RoutePreparationBatch;
use App\Support\Inventory\ProductQuantityPolicy;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Barryvdh\DomPDF\PDF;
use Carbon\CarbonImmutable;

class RoutePreparationDocuments
{
    public function __construct(private readonly RoutePreparationDocumentSnapshot $snapshots)
    {
    }

    public function document(RoutePreparationBatch $batch): array
    {
        return $this->assemble($this->source($batch), tenantTimezone((int) $batch->business_id));
    }

    public static function pdf(string $type, array $document): PDF
    {
        return PdfFacade::loadView('pdf.route-preparation-batches.'.$type, compact('document'))
            ->setPaper($type === 'receipts' ? [0, 0, 396, 612] : 'letter');
    }

    public function source(RoutePreparationBatch $batch): array
    {
        $snapshot = $batch->document_snapshot;
        $legacy = ! is_array($snapshot) || ($snapshot['version'] ?? null) !== RoutePreparationDocumentSnapshot::VERSION;

        if ($legacy) {
            $snapshot = $this->snapshots->capture($batch, $batch->prepared_at ?? $batch->created_at ?? now());
        }

        return [
            'snapshot' => $snapshot,
            'legacy' => $legacy,
            'country' => data_get($snapshot, 'batch.business.country') ?? $batch->business?->country ?? 'GT',
        ];
    }

    public function assemble(array $source, string $timezone): array
    {
        $orders = $source['snapshot']['orders'] ?? [];
        $groups = [];
        foreach ($orders as $index => $order) {
            $sellerId = data_get($order, 'seller.id');
            $key = $sellerId ? 'seller-'.$sellerId : 'unknown-'.$index;
            $groups[$key] ??= ['seller' => $order['seller'] ?? null, 'orders' => []];
            $groups[$key]['orders'][] = $order;
        }
        uasort($groups, fn (array $a, array $b) => $this->sellerKey($a) <=> $this->sellerKey($b));

        foreach ($groups as &$group) {
            usort($group['orders'], fn (array $a, array $b) => $this->orderKey($a) <=> $this->orderKey($b));
            $clients = [];
            $locations = [];
            $dates = [];
            $unknownClients = 0;
            $total = '0.00';
            foreach ($group['orders'] as $order) {
                $clientId = data_get($order, 'customer.id');
                if ($clientId) {
                    $clients[$clientId] = true;
                } else {
                    $unknownClients++;
                }
                $location = implode(', ', array_filter([data_get($order, 'customer.municipality'), data_get($order, 'customer.department')]));
                if ($location !== '') {
                    $locations[$location] = $location;
                }
                if (! empty($order['ordered_at'])) {
                    $date = $this->date($order['ordered_at'], $timezone);
                    $dates[$date] = $date;
                }
                $total = $total !== null && isset($order['total_amount'])
                    ? bcadd($total, (string) $order['total_amount'], 2) : null;
            }
            $group += [
                'products' => $this->products($group['orders']),
                'client_count' => count($clients),
                'unknown_clients' => $unknownClients,
                'locations' => array_values($locations),
                'order_dates' => array_values($dates),
                'total' => $total,
            ];
        }
        unset($group);

        return [
            ...$source,
            'groups' => array_values($groups),
            'orders' => array_merge(...array_column($groups, 'orders')),
            'prepared_at' => $source['prepared_at'] ?? $this->date(data_get($source, 'snapshot.batch.prepared_at'), $timezone),
        ];
    }

    public static function quantity(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : ProductQuantityPolicy::signed((string) $value);
    }

    public function date(?string $value, string $timezone): ?string
    {
        return $value ? CarbonImmutable::parse($value)->setTimezone($timezone)->format('d/m/Y H:i') : null;
    }

    private function orderKey(array $order): array
    {
        return [
            $order['visit_order'] ?? PHP_INT_MAX,
            mb_strtolower((string) (data_get($order, 'customer.commercial_name') ?: data_get($order, 'customer.name'))),
            (int) (data_get($order, 'customer.id') ?? PHP_INT_MAX),
            (int) ($order['pre_sale_id'] ?? PHP_INT_MAX),
        ];
    }

    private function sellerKey(array $group): array
    {
        return [
            mb_strtolower((string) data_get($group, 'seller.name')),
            (int) (data_get($group, 'seller.id') ?? PHP_INT_MAX),
            (int) data_get($group, 'orders.0.pre_sale_id'),
        ];
    }

    /** @param array<int,array<string,mixed>> $orders
     *  @return array<int,array<string,mixed>> */
    private function products(array $orders): array
    {
        $products = [];
        foreach ($orders as $order) {
            foreach ($order['lines'] ?? [] as $line) {
                $product = $line['product'] ?? [];
                $key = ! empty($product['id']) ? 'id:'.$product['id'] : 'snapshot:'.serialize($product);
                $products[$key] ??= ['product' => $product, 'brand' => $product['brand'] ?? null, 'quantity' => '0.0000'];
                $products[$key]['quantity'] = $products[$key]['quantity'] !== null && isset($line['prepared_quantity'])
                    ? bcadd($products[$key]['quantity'], (string) $line['prepared_quantity'], 4) : null;
            }
        }
        usort($products, fn (array $a, array $b) => $this->productKey($a) <=> $this->productKey($b));

        return $products;
    }

    private function productKey(array $row): array
    {
        return [mb_strtolower((string) $row['brand']), mb_strtolower((string) data_get($row, 'product.name')),
            (string) data_get($row, 'product.code'), (int) data_get($row, 'product.id')];
    }
}
