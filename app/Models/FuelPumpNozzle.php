<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FuelPumpNozzle extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'pump_id', 'number', 'fuel_product_id', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    public function pump(): BelongsTo { return $this->belongsTo(FuelPump::class, 'pump_id'); }
}
