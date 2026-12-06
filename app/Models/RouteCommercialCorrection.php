<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RouteCommercialCorrection extends Model
{
    protected $fillable = [
        'business_id', 'branch_id', 'pre_sale_id', 'entry_id', 'superseded_sale_id', 'replacement_sale_id',
        'created_by', 'reason', 'stock_changes',
    ];

    protected $casts = ['stock_changes' => 'array'];
}
