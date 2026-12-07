<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class RouteFelCorrectionPlan extends Model
{
    public const STOCK_SOURCE = 'route_fel_correction';

    protected $fillable = [
        'business_id', 'branch_id', 'entry_id', 'sale_id', 'electronic_document_id',
        'created_by', 'idempotency_key', 'fingerprint', 'reason', 'commercial_snapshot',
        'replacement_sale_id', 'fiscal_document_intent_id',
    ];

    protected $casts = ['commercial_snapshot' => 'array'];

    public function cancellation(): HasOne
    {
        return $this->hasOne(FelCancellationRequest::class);
    }

    public function intent(): BelongsTo
    {
        return $this->belongsTo(FiscalDocumentIntent::class, 'fiscal_document_intent_id');
    }

    public static function assertCanApplyPayment(Sale $sale): void
    {
        if (static::query()->where('business_id', $sale->business_id)->where(fn ($query) => $query
            ->where('sale_id', $sale->id)
            ->orWhere(fn ($replacement) => $replacement->where('replacement_sale_id', $sale->id)
                ->whereDoesntHave('intent', fn ($intent) => $intent->where('status', FiscalDocumentIntent::FINALIZED))))->exists()) {
            throw ValidationException::withMessages(['sale' => 'El cobro requiere finalizar la corrección fiscal de la entrega.']);
        }
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereDoesntHave('intent', fn ($intent) => $intent->where('status', FiscalDocumentIntent::FINALIZED));
    }

    public static function assertCanChangeCollections(int $businessId, int $branchId, Collection $preSaleIds): void
    {
        if ($preSaleIds->isNotEmpty() && static::query()->active()->where('business_id', $businessId)->where('branch_id', $branchId)
            ->whereIn('entry_id', RouteDeliveryBatchPreSale::query()->select('id')->whereIn('pre_sale_id', $preSaleIds))->exists()) {
            throw ValidationException::withMessages(['items' => 'Hay cobros reservados por una corrección fiscal. Finalízala antes de cambiar su liquidación.']);
        }
    }

    public static function allowsReplacementIntent(Sale $sale, self $plan): bool
    {
        return (int) $plan->business_id === (int) $sale->business_id && (int) $plan->branch_id === (int) $sale->branch_id
            && ! $plan->replacement_sale_id && $plan->cancellation?->canFinalizeLocally()
            && $sale->commercialCorrection()->where('entry_id', $plan->entry_id)->where('superseded_sale_id', $plan->sale_id)->exists();
    }
}
