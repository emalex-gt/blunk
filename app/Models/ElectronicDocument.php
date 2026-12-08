<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ElectronicDocument extends Model
{
    protected $fillable = [
        'business_id',
        'sale_id',
        'provider',
        'environment',
        'document_type',
        'internal_reference',
        'status',
        'uuid',
        'series',
        'number',
        'certification_date',
        'issued_at',
        'request_payload',
        'response_payload',
        'metadata',
        'fiscal_identity',
        'xml_base64',
        'pdf_base64',
        'html',
        'error_message',
        'cancelled_at',
        'cancellation_request_payload',
        'cancellation_response_payload',
        'cancellation_reconciliation',
        'created_by',
    ];

    protected $hidden = ['xml_base64'];

    protected $casts = [
        'certification_date' => 'datetime',
        'issued_at' => 'datetime',
        'request_payload' => 'array',
        'response_payload' => 'array',
        'metadata' => 'array',
        'fiscal_identity' => 'array',
        'cancelled_at' => 'datetime',
        'cancellation_request_payload' => 'array',
        'cancellation_response_payload' => 'array',
        'cancellation_reconciliation' => 'array',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(FelCertificationAttempt::class);
    }

    public function fiscalIdentityEvidence(): HasMany
    {
        return $this->hasMany(FelFiscalIdentityEvidence::class);
    }

    public function cancellationRequest(): HasOne
    {
        return $this->hasOne(FelCancellationRequest::class);
    }
}
