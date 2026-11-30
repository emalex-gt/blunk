<?php

namespace App\Support;

use App\Models\FuelTerminal;
use Illuminate\Http\Request;

final class FuelTerminalAccess
{
    public static function requireSecureRequest(Request $request): void
    {
        abort_unless($request->isSecure() || app()->environment('local', 'testing'), 403, 'HTTPS obligatorio.');
    }

    public static function pairingHash(string $code): string
    {
        return hash_hmac('sha256', strtolower($code), (string) config('app.key'));
    }

    public static function requireCredential(Request $request, int $businessId, int $branchId, bool $lock = false): FuelTerminal
    {
        self::requireSecureRequest($request);
        $credential = $request->header('X-Blunk-Terminal', '');
        abort_unless(preg_match('/^[a-zA-Z0-9]{64}$/D', $credential) === 1, 403);

        $query = FuelTerminal::query()->where('business_id', $businessId)->where('branch_id', $branchId)
            ->where('credential_hash', hash('sha256', $credential))
            ->whereNull('revoked_at');
        $terminal = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($terminal?->credential_expires_at?->isFuture(), 403);

        return $terminal;
    }
}
