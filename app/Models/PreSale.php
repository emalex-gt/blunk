<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PreSale extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PICKED = 'picked';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_CONVERTED = 'converted';

    protected $fillable = [
        'business_id',
        'branch_id',
        'route_work_day_id',
        'route_visit_id',
        'route_zone_id',
        'customer_id',
        'seller_id',
        'status',
        'subtotal',
        'discount_total',
        'total',
        'payment_method',
        'agreed_payment_method',
        'payment_method_set_at',
        'payment_method_set_by',
        'notes',
        'submitted_at',
        'processing_started_at',
        'processing_user_id',
        'picked_at',
        'picked_by',
        'converted_at',
        'converted_by',
        'converted_sale_id',
        'fel_eligibility_status',
        'fel_eligibility_reason_code',
        'fel_eligibility_reason',
        'fel_eligibility_checked_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_note',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'total' => 'decimal:2',
        'submitted_at' => 'datetime',
        'processing_started_at' => 'datetime',
        'picked_at' => 'datetime',
        'converted_at' => 'datetime',
        'fel_eligibility_checked_at' => 'datetime',
        'payment_method_set_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(PreSaleItem::class);
    }

    public function currentCommercialSaleId(): ?int
    {
        $replacement = RouteCommercialCorrection::query()
            ->where('pre_sale_id', $this->id)
            ->where('business_id', $this->business_id)
            ->where('branch_id', $this->branch_id)
            ->latest('id')->value('replacement_sale_id');

        return $replacement ? (int) $replacement : ($this->converted_sale_id ? (int) $this->converted_sale_id : null);
    }

    public function canEditBeforePreparation(?string $workDayStatus): bool
    {
        return $workDayStatus === 'closed'
            && $this->status === self::STATUS_SUBMITTED
            && $this->route_visit_id !== null
            && $this->picked_at === null
            && $this->converted_sale_id === null
            && $this->converted_at === null
            && ! ($this->collections_exists ?? $this->collections()->exists())
            && ! ($this->preparation_batch_entries_exists ?? $this->preparationBatchEntries()->exists());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function processingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processing_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function pickedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'picked_by');
    }

    public function convertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'converted_by');
    }

    public function convertedSale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'converted_sale_id');
    }

    public function workDay(): BelongsTo
    {
        return $this->belongsTo(RouteWorkDay::class, 'route_work_day_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(RouteVisit::class, 'route_visit_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(RouteZone::class, 'route_zone_id');
    }

    public function preparationBatchEntries(): HasMany
    {
        return $this->hasMany(RoutePreparationBatchPreSale::class);
    }

    public function deliveryBatchEntries(): HasMany
    {
        return $this->hasMany(RouteDeliveryBatchPreSale::class);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(RoutePreSaleCollection::class);
    }
}
