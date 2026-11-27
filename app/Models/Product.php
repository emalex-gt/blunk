<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_id',
        'category_id',
        'brand_id',
        'location_id',
        'name',
        'description',
        'code',
        'barcode',
        'cost_price',
        'sale_price',
        'stock',
        'min_stock',
        'allow_decimal_quantity',
        'requires_manual_billing_control',
        'location',
        'is_active',
        'image_url',
        'image_public_id',
    ];

    protected $casts = [
        'cost_price' => 'decimal:5',
        'sale_price' => 'decimal:2',
        'stock' => 'decimal:4',
        'min_stock' => 'decimal:4',
        'allow_decimal_quantity' => 'boolean',
        'requires_manual_billing_control' => 'boolean',
        'is_active' => 'boolean',
        'category_id' => 'integer',
        'brand_id' => 'integer',
        'location_id' => 'integer',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function productLocation(): BelongsTo
    {
        return $this->belongsTo(ProductLocation::class, 'location_id');
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function branchStocks(): HasMany
    {
        return $this->hasMany(ProductBranchStock::class);
    }

    public function branchPrices(): HasMany
    {
        return $this->hasMany(BranchProductPrice::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }
}
