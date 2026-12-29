<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FiscalDocumentIntent extends Model
{
    public const PENDING = 'pending';
    public const UNKNOWN = 'unknown';
    public const CERTIFIED = 'certified';
    public const REJECTED = 'rejected';
    public const RETRYABLE = 'retryable';
    public const FINALIZED = 'finalized';
    public const CANCELLED_NO_DTE = 'cancelled_no_dte';

    protected $fillable = [
        'business_id', 'branch_id', 'finalized_sale_id', 'cash_register_session_id', 'credit_customer_id', 'credit_hold_amount', 'created_by', 'country', 'provider',
        'environment', 'document_type', 'operation_type', 'internal_reference',
        'idempotency_key', 'operation_fingerprint', 'status', 'operation_payload', 'fiscal_payload', 'fiscal_identity_context',
        'provider_response', 'negative_reconciliation_count', 'last_reconciliation_at',
        'next_reconciliation_at', 'last_reconciliation_result', 'last_reconciliation_error', 'last_finalization_error',
        'certified_at', 'finalized_at', 'provisional_accepted_at', 'provisional_accepted_by',
        'certification_send_ready', 'certification_dispatched_at', 'certification_dispatch', 'certification_dispatch_response',
    ];

    protected $hidden = ['fiscal_identity_context', 'last_reconciliation_result', 'certification_dispatch_response'];

    protected $casts = [
        'operation_payload' => 'array',
        'fiscal_payload' => 'array',
        'fiscal_identity_context' => 'array',
        'provider_response' => 'array',
        'last_reconciliation_result' => 'array',
        'negative_reconciliation_count' => 'integer',
        'credit_hold_amount' => 'decimal:2',
        'last_reconciliation_at' => 'datetime',
        'next_reconciliation_at' => 'datetime',
        'certified_at' => 'datetime',
        'finalized_at' => 'datetime',
        'provisional_accepted_at' => 'datetime',
        'certification_send_ready' => 'boolean',
        'certification_dispatched_at' => 'datetime',
        'certification_dispatch' => 'array',
        'certification_dispatch_response' => 'array',
    ];

    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function finalizedSale(): BelongsTo { return $this->belongsTo(Sale::class, 'finalized_sale_id'); }
    public function cashRegisterSession(): BelongsTo { return $this->belongsTo(CashRegisterSession::class); }
    public function creditCustomer(): BelongsTo { return $this->belongsTo(Customer::class, 'credit_customer_id'); }
    public function createdBy(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function provisionalAcceptedBy(): BelongsTo { return $this->belongsTo(User::class, 'provisional_accepted_by'); }

    public function isUnresolved(): bool
    {
        return in_array($this->status, [self::PENDING, self::UNKNOWN, self::CERTIFIED, self::RETRYABLE], true);
    }

    public function canAcceptProvisional(): bool
    {
        return $this->status === self::UNKNOWN && $this->operation_type === 'sale'
            && data_get($this->last_reconciliation_result, 'outcome') !== 'dispatch_reserved'
            && ! $this->provisional_accepted_at && ! $this->finalized_sale_id;
    }

    public function hasRecoveredProvisionalInvoice(): bool
    {
        if ($this->status !== self::FINALIZED || ! $this->finalized_at || ! $this->provisional_accepted_at
            || ! $this->provisional_accepted_by || $this->operation_type !== 'sale' || $this->document_type !== 'invoice'
            || $this->country !== 'GT' || $this->provider !== 'digifact' || ! $this->branch_id
            || ! in_array(data_get($this->last_reconciliation_result, 'outcome'), ['found', 'manual_retry_certified'], true)) {
            return false;
        }

        $sale = $this->finalizedSale;
        $uuid = data_get($this->last_reconciliation_result, 'outcome') === 'found'
            ? data_get($this->last_reconciliation_result, 'response.authNumber')
            : data_get($this->fiscal_identity_context, 'snapshot.authorization');

        return $sale && (int) $sale->business_id === (int) $this->business_id
            && (int) $sale->branch_id === (int) $this->branch_id && $sale->document_type === 'invoice'
            && $sale->status === 'completed' && $sale->certification_status === 'certified'
            && $sale->electronic_document_id && is_string($uuid) && filled($uuid)
            && strcasecmp($uuid, (string) $sale->fel_uuid) === 0;
    }

    public function certificationResponseForFinalization(): array
    {
        if (data_get($this->last_reconciliation_result, 'outcome') === 'found') {
            return data_get($this->last_reconciliation_result, 'response.raw') ?? $this->provider_response ?? [];
        }

        return $this->provider_response ?? [];
    }

    public function xmlForFinalization(?string $existingXml, ?string $ordinaryXml): ?string
    {
        if (data_get($this->last_reconciliation_result, 'outcome') === 'found') {
            // Only this result passed reconciliation. Earlier conflicting evidence is retained separately.
            $xml = data_get($this->last_reconciliation_result, 'response.xml');

            return is_string($xml) && filled($xml) ? $xml : $existingXml;
        }

        return $existingXml ?? $this->fiscal_identity_context['certified_xml_base64'] ?? $ordinaryXml;
    }

    public function hasDefinitiveCheckoutRejection(): bool
    {
        return $this->status === self::REJECTED && $this->certification_dispatched_at
            && filled($this->certification_dispatch_response) && ! $this->finalized_sale_id && ! $this->provisional_accepted_at;
    }
}
