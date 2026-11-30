<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FuelPump extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'number', 'name', 'is_active', 'supports_manual', 'supports_automatic'];
    protected $casts = ['is_active' => 'boolean', 'supports_manual' => 'boolean', 'supports_automatic' => 'boolean'];

    public function nozzles(): HasMany { return $this->hasMany(FuelPumpNozzle::class, 'pump_id'); }
}
