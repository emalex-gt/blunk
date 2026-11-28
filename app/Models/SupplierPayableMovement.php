<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupplierPayableMovement extends Model
{
    public const CHARGE = 'charge';

    public const PAYMENT = 'payment';

    public const ADJUSTMENT = 'adjustment';

    public const ADJUSTMENT_REVERSAL = 'adjustment_reversal';

    public const PAYMENT_CANCELLATION = 'payment_cancellation';

    public const CHARGE_CANCELLATION = 'charge_cancellation';

    protected $fillable = [
        'business_id', 'supplier_id', 'account_id', 'branch_id', 'type', 'amount', 'balance_after', 'purchase_id',
        'supplier_payment_id', 'reversal_of_id', 'reason', 'occurred_at', 'created_by', 'idempotency_key', 'request_hash',
        'snapshot', 'import_source', 'historical_id',
    ];

    protected $hidden = ['request_hash', 'idempotency_key'];

    protected $casts = [
        'amount' => 'decimal:5', 'balance_after' => 'decimal:5', 'occurred_at' => 'datetime', 'snapshot' => 'array',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SupplierPayableAccount::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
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

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }
}
