<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentConfirmation extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'decimal:5',
        'registered_at' => 'immutable_datetime',
        'confirmed_at' => 'immutable_datetime',
        'version' => 'integer',
    ];

    public function history(): HasMany
    {
        return $this->hasMany(PaymentConfirmationEvent::class)->orderBy('version');
    }

    public function customerPayment(): BelongsTo
    {
        return $this->belongsTo(CustomerCreditPayment::class, 'operation_id');
    }

    public function supplierPayment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'operation_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
