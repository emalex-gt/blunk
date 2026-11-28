<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerCreditPayment extends Model
{
    public const PENDING_APPLICATION = 'pending_application';

    protected $fillable = [
        'business_id',
        'branch_id',
        'customer_id',
        'customer_credit_account_id',
        'payment_number',
        'amount',
        'payment_method',
        'paid_from_cash_register',
        'cash_register_session_id',
        'reference',
        'notes',
        'status',
        'created_by',
        'cancelled_by',
        'cancelled_at',
        'deferred_application',
        'applied_at',
        'applied_by',
        'cancellation_reason',
    ];

    protected $casts = [
        'payment_number' => 'integer',
        'amount' => 'decimal:2',
        'paid_from_cash_register' => 'boolean',
        'cancelled_at' => 'datetime',
        'deferred_application' => 'boolean',
        'applied_at' => 'datetime',
    ];

    public function scopeWasApplied(Builder $query): Builder
    {
        return $query->whereIn('status', ['completed', 'cancelled'])->where(fn ($query) => $query
            ->where('deferred_application', false)->orWhereNotNull('applied_at'));
    }

    public function getFinancialDateAttribute(): ?\Illuminate\Support\Carbon
    {
        return $this->applied_at ?? $this->created_at;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerCreditAccount::class, 'customer_credit_account_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cashRegisterSession(): BelongsTo
    {
        return $this->belongsTo(CashRegisterSession::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerCreditPaymentAllocation::class, 'payment_id');
    }
}
