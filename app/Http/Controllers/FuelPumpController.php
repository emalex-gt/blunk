<?php

namespace App\Http\Controllers;

use App\Models\FuelPump;
use App\Models\FuelPumpNozzle;
use App\Services\BranchAccessService;
use App\Support\FuelCatalog;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class FuelPumpController extends Controller
{
    private const PUMP_NUMBER_CONSTRAINT = 'fuel_pumps_scope_number_unique';
    private const NOZZLE_NUMBER_CONSTRAINT = 'fuel_nozzles_pump_number_unique';
    private const PUMP_NUMBER_MESSAGE = 'Ya existe un surtidor con ese número en esta sucursal.';
    private const NOZZLE_NUMBER_MESSAGE = 'Ya existe una manguera con ese número en este surtidor.';

    public function index(Request $request): Response
    {
        [$businessId, $branch] = $this->context($request);

        return Inertia::render('Fuel/Pumps', [
            'branch' => $branch->only(['id', 'name', 'code']),
            'pumps' => FuelPump::query()
                ->with(['nozzles' => fn ($query) => $query->orderBy('number')])
                ->where('business_id', $businessId)->where('branch_id', $branch->id)
                ->orderBy('number')->get(),
            'fuelProducts' => FuelCatalog::available($businessId, (int) $branch->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$businessId, $branch] = $this->context($request);
        $data = $this->validatePump($request, $businessId, (int) $branch->id);

        $this->writeNumberedRecord(self::PUMP_NUMBER_CONSTRAINT, self::PUMP_NUMBER_MESSAGE, fn () =>
            FuelPump::query()->create($data + ['business_id' => $businessId, 'branch_id' => $branch->id, 'is_active' => true]));

        return back()->with('success', 'Surtidor creado.');
    }

    public function update(Request $request, FuelPump $pump): RedirectResponse
    {
        [$businessId, $branch] = $this->context($request);
        $branchId = (int) $branch->id;
        $this->scopePump($pump, $businessId, $branchId);
        $data = $this->validatePump($request, $businessId, $branchId, $pump);

        $this->writeNumberedRecord(self::PUMP_NUMBER_CONSTRAINT, self::PUMP_NUMBER_MESSAGE, function () use ($pump, $data, $businessId, $branchId): void {
            $lockedPump = FuelPump::query()->lockForUpdate()->findOrFail($pump->id);
            $this->scopePump($lockedPump, $businessId, $branchId);
            $lockedPump->update($data);
        });

        return back()->with('success', 'Surtidor actualizado.');
    }

    public function storeNozzle(Request $request, FuelPump $pump): RedirectResponse
    {
        [$businessId, $branch] = $this->context($request);
        $branchId = (int) $branch->id;
        $this->scopePump($pump, $businessId, $branchId);
        $data = $this->validateNozzle($request, $pump);

        $this->writeNumberedRecord(self::NOZZLE_NUMBER_CONSTRAINT, self::NOZZLE_NUMBER_MESSAGE, function () use ($pump, $data, $businessId, $branchId): void {
            $lockedPump = FuelPump::query()->lockForUpdate()->findOrFail($pump->id);
            $this->scopePump($lockedPump, $businessId, $branchId);
            FuelCatalog::requireConfigured($businessId, $branchId, (int) $data['fuel_product_id'], true);
            $lockedPump->nozzles()->create($data + ['business_id' => $businessId, 'branch_id' => $branchId]);
        });

        return back()->with('success', 'Manguera creada.');
    }

    public function updateNozzle(Request $request, FuelPump $pump, FuelPumpNozzle $nozzle): RedirectResponse
    {
        [$businessId, $branch] = $this->context($request);
        $branchId = (int) $branch->id;
        $this->scopePump($pump, $businessId, $branchId);
        abort_unless((int) $nozzle->pump_id === (int) $pump->id
            && (int) $nozzle->business_id === $businessId && (int) $nozzle->branch_id === $branchId, 404);
        $data = $this->validateNozzle($request, $pump, $nozzle);

        $this->writeNumberedRecord(self::NOZZLE_NUMBER_CONSTRAINT, self::NOZZLE_NUMBER_MESSAGE, function () use ($pump, $nozzle, $data, $businessId, $branchId): void {
            // Use the same lock order as mobile capture: pump, nozzle, fuel configuration.
            $lockedPump = FuelPump::query()->lockForUpdate()->findOrFail($pump->id);
            $this->scopePump($lockedPump, $businessId, $branchId);
            $lockedNozzle = $lockedPump->nozzles()->where('business_id', $businessId)
                ->where('branch_id', $branchId)->lockForUpdate()->findOrFail($nozzle->id);

            $fuelId = (int) $data['fuel_product_id'];
            if ($fuelId !== (int) $lockedNozzle->fuel_product_id || ($data['is_active'] && ! $lockedNozzle->is_active)) {
                FuelCatalog::requireConfigured($businessId, $branchId, $fuelId, true);
            }

            $lockedNozzle->update($data);
        });

        return back()->with('success', 'Manguera actualizada.');
    }

    private function validatePump(Request $request, int $businessId, int $branchId, ?FuelPump $pump = null): array
    {
        $unique = Rule::unique('fuel_pumps', 'number')->where('business_id', $businessId)->where('branch_id', $branchId);
        if ($pump) {
            $unique->ignore($pump);
        }

        $rules = [
            'number' => ['required', 'integer', 'min:1', 'max:999', $unique],
            'name' => ['required', 'string', 'max:80'],
            'supports_manual' => ['boolean'],
            'supports_automatic' => ['boolean'],
        ];
        if ($pump) {
            $rules['is_active'] = ['required', 'boolean'];
        }

        return $request->validate($rules, ['number.unique' => self::PUMP_NUMBER_MESSAGE]);
    }

    private function validateNozzle(Request $request, FuelPump $pump, ?FuelPumpNozzle $nozzle = null): array
    {
        $unique = Rule::unique('fuel_pump_nozzles', 'number')->where('pump_id', $pump->id);
        if ($nozzle) {
            $unique->ignore($nozzle);
        }

        return $request->validate([
            'number' => ['required', 'integer', 'min:1', 'max:99', $unique],
            'fuel_product_id' => ['required', 'integer', 'min:1'],
            'is_active' => $nozzle ? ['required', 'boolean'] : ['boolean'],
        ], ['number.unique' => self::NOZZLE_NUMBER_MESSAGE]);
    }

    private function writeNumberedRecord(string $constraint, string $message, callable $write): void
    {
        try {
            DB::transaction($write, 2);
        } catch (QueryException $exception) {
            $primaryError = strtok((string) ($exception->errorInfo[2] ?? ''), "\n");
            if ((string) $exception->getCode() === '23505' && str_contains((string) $primaryError, '"'.$constraint.'"')) {
                throw ValidationException::withMessages(['number' => $message]);
            }

            throw $exception;
        }
    }

    private function context(Request $request): array
    {
        abort_unless(Permissions::userHas($request->user(), Permissions::FUEL_MANAGE_PUMPS), 403);
        $businessId = currentBusinessId();
        abort_unless($businessId, 403);
        $branch = app(BranchAccessService::class)->resolveActiveBranch($request->user(), $businessId);

        return [$businessId, $branch];
    }

    private function scopePump(FuelPump $pump, int $businessId, int $branchId): void
    {
        abort_unless((int) $pump->business_id === $businessId && (int) $pump->branch_id === $branchId, 404);
    }
}
