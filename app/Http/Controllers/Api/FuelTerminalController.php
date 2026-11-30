<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FuelTerminal;
use App\Support\FuelAccess;
use App\Support\FuelTerminalAccess;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FuelTerminalController extends Controller
{
    public function pair(Request $request): JsonResponse
    {
        FuelTerminalAccess::requireSecureRequest($request);
        [, $business, $branch] = FuelAccess::requireContext($request, Permissions::FUEL_VIEW, 'fuel:read');
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[a-f0-9]{12}$/iD']]);

        $result = DB::transaction(function () use ($business, $branch, $data): array {
            $terminal = FuelTerminal::query()->where('business_id', $business->id)->where('branch_id', $branch->id)
                ->where('pairing_hash', FuelTerminalAccess::pairingHash($data['code']))->whereNull('revoked_at')
                ->lockForUpdate()->first();

            if (! $terminal?->pairing_expires_at?->isFuture()) {
                throw ValidationException::withMessages(['code' => 'El código de vinculación no está disponible.']);
            }

            $terminal->forceFill(['paired_at' => now()]);

            return $this->issueCredential($terminal);
        }, 2);

        return response()->json(['data' => $result], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function refresh(Request $request): JsonResponse
    {
        [, $business, $branch] = FuelAccess::requireContext($request, Permissions::FUEL_VIEW, 'fuel:read');
        $result = DB::transaction(fn (): array => $this->issueCredential(
            FuelTerminalAccess::requireCredential($request, $business->id, $branch->id, lock: true)
        ), 2);

        return response()->json(['data' => $result], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function current(Request $request): JsonResponse
    {
        [, $business, $branch] = FuelAccess::requireContext($request, Permissions::FUEL_VIEW, 'fuel:read');
        $terminal = FuelTerminalAccess::requireCredential($request, $business->id, $branch->id);

        return response()->json(['data' => $this->terminal($terminal)], 200, ['Cache-Control' => 'no-store, private']);
    }

    private function issueCredential(FuelTerminal $terminal): array
    {
        $credential = Str::random(64);
        $terminal->clearCredentials();
        $terminal->forceFill([
            'credential_hash' => hash('sha256', $credential),
            'credential_expires_at' => now()->addDays(30),
        ])->save();

        return ['terminal' => $this->terminal($terminal), 'credential' => $credential];
    }

    private function terminal(FuelTerminal $terminal): array
    {
        return [
            'id' => $terminal->id,
            'name' => $terminal->name,
            'branch_id' => $terminal->branch_id,
            'pump_ids' => $terminal->activePumpIds(),
            'credential_expires_at' => $terminal->credential_expires_at?->toIso8601String(),
        ];
    }
}
