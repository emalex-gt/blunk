<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierPayableCharge extends Model
{
    public const PENDING = 'pending';

    public const PARTIAL = 'partial';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'business_id', 'supplier_id', 'account_id', 'purchase_id', 'branch_id', 'amount', 'outstanding', 'status',
        'due_date', 'occurred_at', 'created_by', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'snapshot',
        'import_source', 'historical_id',
    ];

    protected $casts = [
        'amount' => 'decimal:5', 'outstanding' => 'decimal:5', 'due_date' => 'date',
        'occurred_at' => 'datetime', 'cancelled_at' => 'datetime', 'snapshot' => 'array',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SupplierPayableAccount::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class, 'supplier_payable_charge_id');
    }
}
