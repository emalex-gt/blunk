<?php

namespace App\Services\Routes;

use App\Models\PreSale;
use App\Models\RouteVisit;
use App\Models\RouteWorkDay;
use App\Support\Inventory\StockReservationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RouteWorkDayVisitClosureService
{
    public const AUTOMATIC_NO_SALE_REASON = 'Cierre automático de jornada: visita sin venta registrada';
    public const DISCARDED_DRAFT_REASON = 'Cierre de jornada: borrador descartado por el vendedor';

    public function drafts(RouteWorkDay $day, bool $lock = false): Collection
    {
        return PreSale::query()->where('business_id', $day->business_id)->where('branch_id', $day->branch_id)
            ->where('route_work_day_id', $day->id)->where('seller_id', $day->seller_id)
            ->where('status', PreSale::STATUS_DRAFT)
            ->whereHas('visit', fn ($query) => $query->where('business_id', $day->business_id)
                ->where('branch_id', $day->branch_id)->where('route_work_day_id', $day->id)
                ->where('seller_id', $day->seller_id)->where('status', '!=', 'with_pre_sale'))
            ->with(['customer:id,name,commercial_name', 'items' => fn ($query) => $query->orderBy('id')])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
    }

    public function draftToken(RouteWorkDay $day, Collection $drafts): string
    {
        return hash_hmac('sha256', json_encode([$day->id, $drafts->map(fn (PreSale $draft) => [
            $draft->getAttributes(), $draft->items->map(fn ($item) => $item->getAttributes())->all(),
        ])->all()], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function markWithoutSale(RouteVisit $visit, ?PreSale $draft, string $reason, ?string $note, ?int $closingActor = null): void
    {
        if ($draft) {
            app(StockReservationService::class)->releasePreSaleReservations($draft);
            if ($closingActor === null) {
                $draft->items()->delete();
            }
            $draft->update([
                'status' => PreSale::STATUS_CANCELLED, 'cancelled_at' => now(),
                ...($closingActor === null ? [] : ['cancelled_by' => $closingActor]),
            ]);
        }

        $visit->update([
            'status' => 'without_sale', 'no_sale_reason' => $reason, 'no_sale_note' => $note, 'finished_at' => now(),
        ]);
    }

    /** @return Builder<RouteVisit> */
    public function eligiblePendingVisits(RouteWorkDay $workDay): Builder
    {
        return RouteVisit::query()
            ->where('business_id', $workDay->business_id)
            ->where('route_work_day_id', $workDay->id)
            ->where('status', 'pending')
            ->whereDoesntHave('preSale', fn (Builder $query) => $query
                ->where('business_id', $workDay->business_id)
                ->where('status', '!=', PreSale::STATUS_CANCELLED));
    }

    public function eligiblePendingVisitsCount(RouteWorkDay $workDay): int
    {
        return $this->eligiblePendingVisits($workDay)->count();
    }

    public function resolveEligiblePendingVisits(RouteWorkDay $workDay): int
    {
        return $this->eligiblePendingVisits($workDay)
            ->lockForUpdate()
            ->update([
                'status' => 'without_sale',
                'no_sale_reason' => self::AUTOMATIC_NO_SALE_REASON,
                'no_sale_note' => null,
                'finished_at' => now(),
            ]);
    }
}
