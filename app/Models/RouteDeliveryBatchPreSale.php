<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouteDeliveryBatchPreSale extends Model
{
    protected $fillable = ['route_delivery_batch_id', 'pre_sale_id', 'sale_id', 'status', 'payment_method', 'agreed_payment_method_snapshot', 'fel_dispatch_status', 'error_message'];

    public function batch(): BelongsTo { return $this->belongsTo(RouteDeliveryBatch::class, 'route_delivery_batch_id'); }
    public function preSale(): BelongsTo { return $this->belongsTo(PreSale::class); }
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }

    public function postConversionCollections(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RoutePostConversionCollection::class);
    }

    public function matchesCurrentSale(PreSale $preSale): bool
    {
        return (int) $preSale->id === (int) $this->pre_sale_id && $this->sale_id !== null
            && $preSale->currentCommercialSaleId() === (int) $this->sale_id;
    }
    public function externalDeliveryReconciliationItem(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(RouteExternalDeliveryReconciliationItem::class); }
    public function deliveryStop(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(RouteDeliveryStop::class); }
    public function operationReturn(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(RouteOperationReturn::class)->where('status', 'completed'); }
}
