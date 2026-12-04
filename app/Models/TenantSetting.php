<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSetting extends Model
{
    protected $fillable = [
        'business_id',
        'use_product_images',
        'max_users',
        'company_logo_url',
        'company_logo_public_id',
        'company_name',
        'company_tax_id',
        'company_address',
        'company_phone',
        'receipt_format',
        'use_branches',
        'products_shared_across_branches',
        'pricing_scope',
        'allow_manual_price',
        'manual_price_min_margin_percent',
        'manual_price_percentage_mode',
        'manual_price_min_markup_percent',
        'manual_price_max_discount_percent',
        'remember_last_customer_product_price',
        'pre_sale_price_type_id',
        'pre_sale_allow_manual_price',
        'route_pre_sale_invoicing_mode',
        'route_pre_sale_stock_deduction_timing',
        'route_pre_sale_require_fel_eligible_customer',
        'route_collection_responsibility',
        'route_delivery_tracking',
        'route_cash_custody_policy',
        'allow_receipts',
        'allow_invoices',
        'enable_credit_sales',
        'supplier_payables_enabled',
        'credit_statement_view',
        'credit_notebook_colors',
        'manual_billing_control_enabled',
        'payment_confirmations_enabled',
        'defer_customer_check_payments',
        'payment_confirmation_methods',
        'enable_credit_reservations',
        'reserve_stock_on_credit_reservations',
        'allow_negative_stock',
        'show_other_branches_stock_in_pos',
        'allow_duplicate_product_codes',
        'allow_duplicate_product_barcodes',
        'show_product_code_on_receipts',
        'show_product_barcode_on_receipts',
    ];

    protected $casts = [
        'credit_notebook_colors' => 'array',
        'use_product_images' => 'boolean',
        'use_branches' => 'boolean',
        'products_shared_across_branches' => 'boolean',
        'allow_manual_price' => 'boolean',
        'manual_price_min_margin_percent' => 'decimal:2',
        'manual_price_min_markup_percent' => 'decimal:2',
        'manual_price_max_discount_percent' => 'decimal:2',
        'remember_last_customer_product_price' => 'boolean',
        'pre_sale_allow_manual_price' => 'boolean',
        'route_pre_sale_require_fel_eligible_customer' => 'boolean',
        'allow_receipts' => 'boolean',
        'allow_invoices' => 'boolean',
        'enable_credit_sales' => 'boolean',
        'supplier_payables_enabled' => 'boolean',
        'manual_billing_control_enabled' => 'boolean',
        'payment_confirmations_enabled' => 'boolean',
        'defer_customer_check_payments' => 'boolean',
        'payment_confirmation_methods' => 'array',
        'enable_credit_reservations' => 'boolean',
        'reserve_stock_on_credit_reservations' => 'boolean',
        'allow_negative_stock' => 'boolean',
        'show_other_branches_stock_in_pos' => 'boolean',
        'allow_duplicate_product_codes' => 'boolean',
        'allow_duplicate_product_barcodes' => 'boolean',
        'show_product_code_on_receipts' => 'boolean',
        'show_product_barcode_on_receipts' => 'boolean',
        'max_users' => 'integer',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
