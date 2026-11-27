<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManualBillingControlItem extends Model
{
    protected $fillable = ['manual_billing_control_id', 'product_id', 'sale_item_id', 'quantity'];
    protected $casts = ['quantity' => 'decimal:4'];
    public function control(): BelongsTo { return $this->belongsTo(ManualBillingControl::class, 'manual_billing_control_id'); }
}
