<?php

namespace App\Models;

use App\Services\Fel\Providers\Digifact\DigifactCancellationResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FelCancellationRequest extends Model
{
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';
    public const UNKNOWN = 'unknown';
    public const MANUAL_RESOLUTION_REQUIRED = 'manual_resolution_required';

    protected $fillable = [
        'business_id',
        'sale_id',
        'electronic_document_id',
        'requested_by',
        'finalized_by',
        'provider',
        'environment',
        'uuid',
        'reason',
        'status',
        'request_payload',
        'response_payload',
        'recovery_confirmation',
        'last_error',
        'finalization_error',
        'attempted_at',
        'confirmed_at',
        'finalized_at',
        'resolved_at',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
        'recovery_confirmation' => 'array',
        'attempted_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'finalized_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function electronicDocument(): BelongsTo
    {
        return $this->belongsTo(ElectronicDocument::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(FelCancellationEvent::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::CONFIRMED,
            self::REJECTED,
            self::MANUAL_RESOLUTION_REQUIRED,
        ], true);
    }

    public function canFinalizeLocally(): bool
    {
        if ($this->status === self::CONFIRMED) {
            return $this->confirmed_at !== null;
        }
        if ($this->status !== self::MANUAL_RESOLUTION_REQUIRED || ! $this->confirmed_at) {
            return false;
        }

        $evidence = $this->recovery_confirmation['evidence'] ?? null;
        if (is_array($evidence) && isset($evidence['evidence_event_id'])
            && strcasecmp((string) ($evidence['uuid'] ?? ''), (string) $this->uuid) === 0) {
            return $this->events()->whereKey($evidence['evidence_event_id'])->where('kind', 'evidence_recorded')
                ->whereNotNull('document')->where('data->outcome', 'cancelled')->exists()
                && $this->events()->where('kind', 'evidence_approved')
                    ->where('data->evidence_id', (string) $evidence['evidence_event_id'])->exists();
        }

        $response = $this->recovery_confirmation['response'] ?? $this->response_payload;

        return DigifactCancellationResponse::confirms($response ?? [], (string) $this->uuid);
    }
}
