<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Business;

class BusinessLogo
{
    public static function forPrint(Business $business, ?Branch $branch = null): ?string
    {
        $businessLogo = $business->logo_url ?: $business->tenantSetting?->company_logo_url;

        if (! module_enabled('branches', (int) $business->id)) {
            return $businessLogo;
        }

        return $branch?->logo_url ?: $businessLogo;
    }

    /** @return array{logo_url: ?string, logo_original_url: ?string} */
    public static function printSources(?string $original, string $format): array
    {
        $transformation = match ($format) {
            'ticket' => 'c_limit,w_600,h_300',
            'document' => 'c_limit,w_1000,h_500',
            default => null,
        };
        $variant = $original && $transformation ? self::cloudinaryVariant($original, $transformation) : null;

        return ['logo_url' => $variant ?? $original, 'logo_original_url' => $original];
    }

    private static function cloudinaryVariant(string $url, string $transformation): ?string
    {
        $configuration = parse_url((string) config('cloudinary.cloud_url'));
        $account = $configuration['host'] ?? null;
        if (($configuration['scheme'] ?? null) !== 'cloudinary' || ! $account || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $account)) {
            return null;
        }

        $prefix = 'https://res.cloudinary.com/'.$account.'/image/upload/';
        if (! str_starts_with($url, $prefix)) {
            return null;
        }

        // A versioned original or a simple unversioned root image has no signed,
        // private, or ambiguous transformation segments to reinterpret.
        $asset = substr($url, strlen($prefix));
        if (! preg_match('~\A(?:v[0-9]+/(?:[A-Za-z0-9_-]+/)*)?[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:png|jpe?g|webp|avif)\z~i', $asset)) {
            return null;
        }

        return $prefix.$transformation.'/'.$asset;
    }
}
