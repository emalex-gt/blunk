<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreditReceiptLine extends Model
{
    protected $fillable = [
        'business_id',
        'branch_id',
        'credit_receipt_id',
        'product_id',
        'variant_id',
        'product_name',
        'sku',
        'issued_barcode',
        'quantity',
        'qty_reserved',
        'qty_invoiced',
        'qty_cancelled',
        'qty_pending',
        'unit_price',
        'discount_amount',
        'subtotal_before_discount','line_discount_amount','general_discount_amount','total_after_discount','line_discount_reason',
        'line_total',
        'pending_total',
        'status',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'qty_reserved' => 'decimal:4',
        'qty_invoiced' => 'decimal:4',
        'qty_cancelled' => 'decimal:4',
        'qty_pending' => 'decimal:4',
        'unit_price' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'subtotal_before_discount' => 'decimal:2','line_discount_amount' => 'decimal:2','general_discount_amount' => 'decimal:2','total_after_discount' => 'decimal:2',
        'line_total' => 'decimal:2',
        'pending_total' => 'decimal:2',
    ];

    public function scopeOpenForStockReservation(Builder $query, int $businessId): Builder
    {
        return $query->where('credit_receipt_lines.business_id', $businessId)
            ->whereIn('credit_receipt_lines.status', ['pending', 'partially_invoiced'])
            ->where('credit_receipt_lines.qty_pending', '>', 0)
            ->whereHas('receipt', fn (Builder $receipt) => $receipt
                ->where('credit_receipts.business_id', $businessId)
                ->whereColumn('credit_receipts.branch_id', 'credit_receipt_lines.branch_id')
                ->whereIn('credit_receipts.status', ['pending', 'partially_invoiced'])
                ->whereNull('credit_receipts.cancelled_at'))
            ->whereHas('product', fn (Builder $product) => $product->where('products.business_id', $businessId))
            ->whereExists(fn ($branch) => $branch->from('branches')
                ->whereColumn('branches.id', 'credit_receipt_lines.branch_id')
                ->where('branches.business_id', $businessId));
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(CreditReceipt::class, 'credit_receipt_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(CreditReceiptLineInvoice::class);
    }
}
