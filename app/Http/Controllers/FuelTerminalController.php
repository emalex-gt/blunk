<?php

namespace App\Http\Controllers;

use App\Models\FuelPump;
use App\Models\FuelTerminal;
use App\Services\BranchAccessService;
use App\Support\FuelTerminalAccess;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class FuelTerminalController extends Controller
{
    public function index(Request $request): Response
    {
        [$businessId, $branches] = $this->context($request);
        $terminals = $this->scopedTerminals($businessId, $branches)->with('pumps:id')
            ->orderBy('name')->orderBy('id')->get();

        return Inertia::render('Fuel/Terminals', [
            'branches' => $branches->map->only(['id', 'name', 'code'])->values(),
            'pumps' => FuelPump::query()->where('business_id', $businessId)->whereIn('branch_id', $branches->modelKeys())
                ->orderBy('number')->get(['id', 'branch_id', 'number', 'name', 'is_active']),
            'terminals' => $terminals->map(fn (FuelTerminal $terminal): array => [
                'id' => $terminal->id, 'name' => $terminal->name, 'branch_id' => $terminal->branch_id,
                'status' => $terminal->status(),
                'pump_ids' => $terminal->pumps->modelKeys(),
                'paired_at' => $terminal->paired_at?->toIso8601String(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$businessId, $branches] = $this->context($request);
        $data = $this->validateTerminal($request, $branches);

        DB::transaction(function () use ($businessId, $data): void {
            $terminal = new FuelTerminal;
            $terminal->forceFill(['business_id' => $businessId]);
            $this->saveAssignments($terminal, $data);
        }, 2);

        return back()->with('success', 'Terminal creado.');
    }

    public function update(Request $request, int $terminal): RedirectResponse
    {
        [$businessId, $branches] = $this->context($request);
        $query = $this->scopedTerminals($businessId, $branches);
        abort_unless((clone $query)->whereKey($terminal)->exists(), 404);
        $data = $this->validateTerminal($request, $branches);

        DB::transaction(function () use ($query, $terminal, $data): void {
            $existing = (clone $query)->lockForUpdate()->findOrFail($terminal);
            if ((int) $existing->branch_id !== (int) $data['branch_id']) {
                $existing->pumps()->detach();
                $existing->clearCredentials();
                $existing->forceFill(['paired_at' => null, 'revoked_at' => now()]);
            }
            $this->saveAssignments($existing, $data);
        }, 2);

        return back()->with('success', 'Terminal actualizado.');
    }

    public function pairingCode(Request $request, int $terminal): JsonResponse
    {
        FuelTerminalAccess::requireSecureRequest($request);
        [$businessId, $branches] = $this->context($request);

        $data = DB::transaction(function () use ($businessId, $branches, $terminal): array {
            $existing = $this->scopedTerminals($businessId, $branches)->lockForUpdate()->findOrFail($terminal);
            $code = strtoupper(bin2hex(random_bytes(6)));
            $expiresAt = now()->addMinutes(5);
            $existing->clearCredentials();
            $existing->forceFill([
                'pairing_hash' => FuelTerminalAccess::pairingHash($code),
                'pairing_expires_at' => $expiresAt,
                'revoked_at' => null,
            ])->save();

            return ['code' => $code, 'expires_at' => $expiresAt->toIso8601String()];
        }, 2);

        return response()->json(['data' => $data], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function revoke(Request $request, int $terminal): RedirectResponse
    {
        [$businessId, $branches] = $this->context($request);

        DB::transaction(function () use ($businessId, $branches, $terminal): void {
            $existing = $this->scopedTerminals($businessId, $branches)->lockForUpdate()->findOrFail($terminal);
            $existing->clearCredentials();
            $existing->forceFill(['revoked_at' => now()])->save();
        }, 2);

        return back()->with('success', 'Terminal revocado.');
    }

    private function saveAssignments(FuelTerminal $terminal, array $data): void
    {
        $pumpIds = $data['pump_ids'];
        $scope = ['business_id' => $terminal->business_id, 'branch_id' => $data['branch_id']];
        if (FuelPump::query()->where($scope)->whereIn('id', $pumpIds)->count() !== count($pumpIds)) {
            throw ValidationException::withMessages(['pump_ids' => 'Los surtidores deben pertenecer a la sucursal del terminal.']);
        }

        $terminal->forceFill(['name' => $data['name'], 'branch_id' => $data['branch_id']])->save();
        $terminal->pumps()->syncWithPivotValues($pumpIds, $scope);
    }

    private function validateTerminal(Request $request, Collection $branches): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'branch_id' => ['required', 'integer', Rule::in($branches->modelKeys())],
            'pump_ids' => ['present', 'array', 'list', 'max:999'],
            'pump_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], ['branch_id.in' => 'Selecciona una sucursal autorizada.']);
    }

    private function context(Request $request): array
    {
        abort_unless(Permissions::userHas($request->user(), Permissions::FUEL_MANAGE_TERMINALS), 403);
        $businessId = currentBusinessId();
        abort_unless($businessId, 403);
        $branches = app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId);
        abort_if($branches->isEmpty(), 403);

        return [$businessId, $branches];
    }

    private function scopedTerminals(int $businessId, Collection $branches): Builder
    {
        return FuelTerminal::query()->where('business_id', $businessId)->whereIn('branch_id', $branches->modelKeys());
    }
}
