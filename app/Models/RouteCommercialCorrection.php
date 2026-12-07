<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RouteCommercialCorrection extends Model
{
    protected $fillable = [
        'business_id', 'branch_id', 'pre_sale_id', 'entry_id', 'superseded_sale_id', 'replacement_sale_id',
        'created_by', 'reason', 'stock_changes', 'financial_snapshot',
    ];

    protected $casts = ['stock_changes' => 'array', 'financial_snapshot' => 'array'];

    public function preSale(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PreSale::class);
    }

    public static function recognizedPayment(): Builder
    {
        return DB::table('route_commercial_corrections as carried')->selectRaw('1')
            ->whereColumn('carried.superseded_sale_id', 'sale_payments.sale_id')
            ->whereRaw("(carried.financial_snapshot->>'payment_id' = sale_payments.id::text
                OR (carried.financial_snapshot->'payment_ids') @> jsonb_build_array(sale_payments.id))");
    }

    public function scopeContinuesRouteCollections(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(fn ($scope) => $scope
            ->whereIn('financial_snapshot->source', ['delivery_collection', 'post_conversion_collection'])
            ->orWhere('financial_snapshot->route_collection_continuation', true));
    }

    public static function historicalSaleIdsFor(\Illuminate\Database\Eloquent\Builder $currentSales): Builder
    {
        return DB::table('route_commercial_corrections as prior')
            ->join('route_commercial_corrections as last', 'last.pre_sale_id', '=', 'prior.pre_sale_id')
            ->whereIn('last.replacement_sale_id', $currentSales)
            ->whereNotExists(fn ($later) => $later->selectRaw('1')->from('route_commercial_corrections as later')
                ->whereColumn('later.pre_sale_id', 'last.pre_sale_id')->whereColumn('later.id', '>', 'last.id'))
            ->whereNotNull('prior.financial_snapshot->payment_id')
            ->select('prior.superseded_sale_id');
    }
}
