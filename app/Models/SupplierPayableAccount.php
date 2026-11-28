<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierPayableAccount extends Model
{
    protected $fillable = ['business_id', 'supplier_id', 'current_balance'];

    protected $casts = ['current_balance' => 'decimal:5'];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function charges(): HasMany
    {
        return $this->hasMany(SupplierPayableCharge::class, 'account_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'account_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(SupplierPayableMovement::class, 'account_id');
    }
}
