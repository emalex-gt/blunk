<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreditReceipt extends Model
{
    protected $fillable = [
        'business_id',
        'branch_id',
        'customer_id',
        'customer_name',
        'customer_doc_type',
        'customer_doc_number',
        'customer_address',
        'customer_address_reference',
        'customer_municipality',
        'customer_department',
        'customer_phone',
        'issued_previous_balance',
        'issued_new_balance',
        'issued_identity',
        'receipt_number',
        'status',
        'subtotal',
        'discount_amount',
        'snapshot_version','discount_type','discount_value','discount_reason',
        'total',
        'pending_total',
        'notes',
        'created_by',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $hidden = ['issued_identity'];

    protected $casts = [
        'receipt_number' => 'integer',
        'issued_previous_balance' => 'decimal:2',
        'issued_new_balance' => 'decimal:2',
        'issued_identity' => 'array',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'total' => 'decimal:2',
        'pending_total' => 'decimal:2',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $receipt): void {
            if ($receipt->isDirty(['issued_previous_balance', 'issued_new_balance', 'issued_identity'])) {
                throw new \LogicException('El snapshot de emisión de un recibo de crédito es inmutable.');
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CreditReceiptLine::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
