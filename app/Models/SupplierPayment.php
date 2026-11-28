<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierPayment extends Model
{
    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'business_id', 'supplier_id', 'account_id', 'branch_id', 'payment_number', 'amount', 'method', 'status',
        'reference', 'notes', 'unallocated_amount', 'advance_amount', 'advance_remaining', 'idempotency_key', 'request_hash',
        'cash_register_session_id', 'cash_movement_id', 'reversal_cash_movement_id', 'occurred_at', 'created_by',
        'cancelled_at', 'cancelled_by', 'cancellation_reason', 'snapshot', 'import_source', 'historical_id',
    ];

    protected $hidden = ['request_hash', 'idempotency_key'];

    protected $casts = [
        'payment_number' => 'integer', 'amount' => 'decimal:5', 'unallocated_amount' => 'decimal:5',
        'advance_amount' => 'decimal:5', 'advance_remaining' => 'decimal:5', 'occurred_at' => 'datetime',
        'cancelled_at' => 'datetime', 'snapshot' => 'array',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SupplierPayableAccount::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function creator(): BelongsTo
    {
        return $this->createdBy();
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }
}
