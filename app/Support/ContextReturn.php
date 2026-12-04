<?php

namespace App\Support;

use App\Models\PaymentConfirmation;
use Illuminate\Http\Request;

final class ContextReturn
{
    /** @param array<string, string> $destinations Exact local paths and the permissions required to open them. */
    public static function resolve(Request $request, array $destinations): ?string
    {
        $value = self::candidate($request);
        if ($value === null) {
            return null;
        }

        $path = explode('?', $value, 2)[0];
        if (! isset($destinations[$path]) || ! Permissions::userHas($request->user(), $destinations[$path])) {
            return null;
        }

        return $value;
    }

    /**
     * Accept a confirmation as the origin of its own document or account only.
     * The caller supplies the branch scope already authorized for the destination.
     */
    public static function confirmation(Request $request, int $businessId, array $branchIds, string $type, array $identity): ?string
    {
        $value = self::candidate($request);
        if ($value === null || ! preg_match('~/([1-9][0-9]*)$~D', explode('?', $value, 2)[0], $matches)) {
            return null;
        }

        $id = filter_var($matches[1], FILTER_VALIDATE_INT);
        if ($id === false) {
            return null;
        }

        $url = self::resolve($request, [
            route('payment-confirmations.show', $id, false) => 'payment_confirmations.view',
        ]);
        if ($url === null) {
            return null;
        }

        return PaymentConfirmation::query()->where('business_id', $businessId)
            ->whereIn('branch_id', $branchIds)->where('operation_type', $type)
            ->where($identity)->whereKey($id)->exists() ? $url : null;
    }

    private static function candidate(Request $request): ?string
    {
        $value = $request->input('return_to');

        return is_string($value) && strlen($value) <= 2048
            && str_starts_with($value, '/') && ! str_starts_with($value, '//')
            && ! preg_match('/[\x00-\x20\x7f#\\\\]/', $value)
                ? $value : null;
    }
}
