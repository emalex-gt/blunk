<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPaymentAllocation extends Model
{
    public const PAYMENT = 'payment';

    public const ADVANCE = 'advance';

    protected $fillable = [
        'business_id', 'supplier_payment_id', 'supplier_payable_charge_id', 'amount', 'kind', 'occurred_at', 'created_by',
        'reversed_at', 'reversed_by', 'snapshot', 'import_source', 'historical_id',
    ];

    protected $casts = [
        'amount' => 'decimal:5', 'occurred_at' => 'datetime', 'reversed_at' => 'datetime', 'snapshot' => 'array',
    ];

    public function charge(): BelongsTo
    {
        return $this->belongsTo(SupplierPayableCharge::class, 'supplier_payable_charge_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }
}
