<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
}
