<?php

namespace App\Services\Routes;

use App\Models\RoutePreparationBatch;
use Illuminate\Validation\ValidationException;

class RouteGlobalPreparationDocuments
{
    public function __construct(private readonly RoutePreparationDocuments $documents)
    {
    }

    public function forBatches(int $businessId, int $branchId, array $batchIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $batchIds)));
        if ($ids === []) throw ValidationException::withMessages(['batch_ids' => 'Seleccione al menos un lote de preparación.']);
        $batches = RoutePreparationBatch::query()->where('business_id', $businessId)->where('branch_id', $branchId)->whereIn('id', $ids)
            ->where('status', RoutePreparationBatch::STATUS_COMPLETED)->orderBy('id')->get();
        if ($batches->count() !== count($ids)) throw ValidationException::withMessages(['batch_ids' => 'Uno de los lotes no pertenece a la sucursal actual o no está completado.']);

        $timezone = tenantTimezone($businessId);
        $sources = $batches->map(fn (RoutePreparationBatch $batch) => $this->documents->source($batch));
        if (count($ids) === 1) {
            return $this->documents->assemble($sources->first(), $timezone) + ['batch_ids' => $ids];
        }

        $orders = [];
        foreach ($batches as $index => $batch) {
            $source = $sources[$index];
            $batchInfo = $source['snapshot']['batch'] ?? [];
            foreach ($source['snapshot']['orders'] ?? [] as $order) {
                $orders[] = $order + [
                    'document_batch' => $batchInfo + ['id' => $batch->id],
                    'document_legacy' => $source['legacy'],
                ];
            }
        }
        $document = $this->documents->assemble([
            'batch_ids' => $ids,
            'snapshot' => ['orders' => $orders],
            'country' => $sources->first()['country'],
            'legacy' => $sources->contains('legacy', true),
        ], $timezone);
        foreach ($document['groups'] as &$group) {
            $batchesForSeller = collect($group['orders'])->pluck('document_batch')->unique('id');
            $labels = fn (string $field) => $batchesForSeller->pluck($field)->filter()->unique()->implode(' · ') ?: null;
            $group['batch_label'] = ($batchesForSeller->count() === 1 ? 'Lote #' : 'Lotes #')
                .$batchesForSeller->pluck('id')->sort()->implode(', #');
            $group['document_batch'] = [
                'business' => ['name' => $labels('business.name')],
                'branch' => ['name' => $labels('branch.name')],
                'zone' => ['name' => $labels('zone.name')],
                'work_day' => ['work_date' => $labels('work_day.work_date')],
            ];
            $group['prepared_at'] = $batchesForSeller->pluck('prepared_at')->filter()
                ->map(fn (string $value) => $this->documents->date($value, $timezone))->unique()->implode(' · ') ?: null;
        }
        unset($group);

        return $document;
    }
}
