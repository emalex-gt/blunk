<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class SaleRefund extends Model
{
    protected $fillable = [
        'business_id', 'branch_id', 'route_operation_return_id', 'sale_id', 'sale_payment_id',
        'amount', 'original_payment_method', 'refund_method', 'status', 'reference',
        'refunded_to', 'refunded_by', 'refunded_at', 'cash_register_session_id',
        'cash_movement_id', 'idempotency_key', 'route_commercial_correction_id', 'refund_source', 'reason', 'evidence',
    ];

    protected $casts = ['amount' => 'decimal:2', 'refunded_at' => 'datetime'];

    public function operationReturn(): BelongsTo { return $this->belongsTo(RouteOperationReturn::class, 'route_operation_return_id'); }
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }
    public function payment(): BelongsTo { return $this->belongsTo(SalePayment::class, 'sale_payment_id'); }
    public function refundedBy(): BelongsTo { return $this->belongsTo(User::class, 'refunded_by'); }
    public function cashSession(): BelongsTo { return $this->belongsTo(CashRegisterSession::class, 'cash_register_session_id'); }
    public function cashMovement(): BelongsTo { return $this->belongsTo(CashMovement::class); }

    public static function custodyByCollection(string $foreignKey): \Illuminate\Database\Query\Builder
    {
        return DB::table('sale_refunds')->join('sale_payments', 'sale_payments.id', '=', 'sale_refunds.sale_payment_id')
            ->where('sale_refunds.refund_source', 'custody')->where('sale_refunds.status', 'confirmed')
            ->whereNotNull("sale_payments.{$foreignKey}")
            ->select("sale_payments.{$foreignKey} as collection_id")->selectRaw('SUM(sale_refunds.amount) as amount')
            ->groupBy("sale_payments.{$foreignKey}");
    }

    public static function remainingCustody(RouteDeliveryCollection|RoutePostConversionCollection|RoutePreSaleCollection $collection): string
    {
        $key = match (true) {
            $collection instanceof RouteDeliveryCollection => 'route_delivery_collection_id',
            $collection instanceof RoutePostConversionCollection => 'route_post_conversion_collection_id',
            default => null,
        };
        $returned = $key ? self::custodyByCollection($key)->where("sale_payments.{$key}", $collection->id)->first()?->amount : 0;

        return bcsub($collection->amount, (string) ($returned ?? 0), 2);
    }
}
