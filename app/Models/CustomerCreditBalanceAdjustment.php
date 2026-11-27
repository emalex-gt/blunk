<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerCreditBalanceAdjustment extends Model
{
    protected $fillable = [
        'business_id', 'branch_id', 'customer_id', 'customer_credit_account_id',
        'idempotency_key', 'direction', 'amount', 'reason', 'reversal_of_id',
        'reversed_by', 'reversed_at', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerCreditAccount::class, 'customer_credit_account_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }
}
