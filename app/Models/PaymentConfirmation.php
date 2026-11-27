<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
}
