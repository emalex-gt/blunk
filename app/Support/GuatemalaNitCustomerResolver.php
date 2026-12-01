<?php

namespace App\Support;

use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerTaxLookup;
use App\Services\Fel\FelException;
use App\Services\Fel\Providers\Digifact\DigifactClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class GuatemalaNitCustomerResolver
{
    public const INVALID_NIT_MESSAGE = 'Debes ingresar un NIT válido. No se permite CF para créditos.';
    public const LOOKUP_ERROR_MESSAGE = 'No se pudo validar el NIT. Verifica el número e inténtalo nuevamente.';
    public const EXISTING_UNVERIFIED_NIT_MESSAGE = 'Este cliente existe, pero su NIT aún no ha sido validado fiscalmente. Valídalo nuevamente para emitir factura FEL.';

    public static function normalize(?string $nit): string
    {
        return CustomerIdentity::normalizeTaxId($nit) ?? '';
    }

    public static function resolve(Business $business, ?string $nit, bool $allowCache = true, bool $requireVerifiedExisting = false): array
    {
        $normalizedNit = self::normalize($nit);

        if ($normalizedNit === '' || $normalizedNit === 'CF' || ! preg_match('/^[A-Z0-9]+$/', $normalizedNit)) {
            throw ValidationException::withMessages([
                'nit' => self::INVALID_NIT_MESSAGE,
                'to_customer_doc_number' => self::INVALID_NIT_MESSAGE,
            ]);
        }

        $existing = self::findExistingCustomer($business, $normalizedNit);

        if ($existing
            && (! $requireVerifiedExisting || ($existing->tax_lookup_verified_at && $existing->name_locked))
            && TextEncoding::fieldsWithMojibake([
                'name' => $existing->name,
                'commercial_name' => $existing->commercial_name,
                'contact_name' => $existing->contact_name,
                'address' => $existing->address,
            ]) === []
        ) {
            if ($existing->doc_type !== 'NIT' || self::normalize($existing->doc_number) !== $normalizedNit) {
                $existing->forceFill(['doc_type' => 'NIT', 'doc_number' => $normalizedNit])->save();
            }

            return [
                'customer' => $existing->refresh(),
                'source' => 'existing',
                'nit' => $normalizedNit,
            ];
        }

        try {
            if ($allowCache) {
                $cache = CustomerTaxLookup::query()
                    ->where('business_id', $business->id)
                    ->where('country', 'GT')
                    ->where('doc_type', 'NIT')
                    ->where('doc_number', $normalizedNit)
                    ->first();

                if ($cache && $cache->last_lookup_at?->greaterThanOrEqualTo(now()->subDays(30)) && ! self::lookupHasMojibake($cache->name, $cache->raw_response)) {
                    return [
                        'customer' => self::saveVerifiedCustomer($business, $cache->doc_number, $cache->name, $cache->raw_response),
                        'source' => 'cache',
                        'nit' => $cache->doc_number,
                        'raw' => $cache->raw_response,
                    ];
                }
            }

            $result = DigifactClient::forBusiness($business)->lookupNit($normalizedNit);
            $raw = $result['raw'] ?? null;
            $nitResult = self::normalize($result['nit'] ?? $normalizedNit);
            $name = trim((string) ($result['name'] ?? ''));

            if ($name === '') {
                throw new FelException('Digifact no devolvió nombre para el NIT.');
            }

            if (TextEncoding::hasMojibake($name)) {
                throw new FelException('Digifact devolvió un nombre con caracteres inválidos.');
            }

            CustomerTaxLookup::query()->updateOrCreate(
                [
                    'business_id' => $business->id,
                    'country' => 'GT',
                    'doc_type' => 'NIT',
                    'doc_number' => $nitResult,
                ],
                [
                    'name' => $name,
                    'provider' => 'digifact',
                    'raw_response' => $raw,
                    'last_lookup_at' => now(),
                ],
            );

            return [
                'customer' => self::saveVerifiedCustomer($business, $nitResult, $name, is_array($raw) ? $raw : null),
                'source' => 'digifact_created',
                'nit' => $nitResult,
                'raw' => $raw,
            ];
        } catch (Throwable $exception) {
            Log::warning('Guatemala NIT customer resolve failed', [
                'business_id' => $business->id,
                'nit' => $normalizedNit,
                'error' => $exception->getMessage(),
            ]);

            if ($existing && $requireVerifiedExisting) {
                throw ValidationException::withMessages([
                    'nit' => self::EXISTING_UNVERIFIED_NIT_MESSAGE,
                    'to_customer_doc_number' => self::EXISTING_UNVERIFIED_NIT_MESSAGE,
                ]);
            }

            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'nit' => self::LOOKUP_ERROR_MESSAGE,
                'to_customer_doc_number' => self::LOOKUP_ERROR_MESSAGE,
            ]);
        }
    }

    public static function lookupTaxData(
        Business $business,
        ?string $nit,
        bool $allowCache = true,
        bool $ignoreBadCache = true,
        bool $preserveProviderFailure = false,
    ): array {
        $normalizedNit = self::normalize($nit);

        if ($normalizedNit === '' || $normalizedNit === 'CF' || ! preg_match('/^[A-Z0-9]+$/', $normalizedNit)) {
            throw ValidationException::withMessages([
                'nit' => self::INVALID_NIT_MESSAGE,
            ]);
        }

        if ($allowCache) {
            $cache = CustomerTaxLookup::query()
                ->where('business_id', $business->id)
                ->where('country', 'GT')
                ->where('doc_type', 'NIT')
                ->where('doc_number', $normalizedNit)
                ->first();

            if ($cache && $cache->last_lookup_at?->greaterThanOrEqualTo(now()->subDays(30))) {
                $clean = ! self::lookupHasMojibake($cache->name, $cache->raw_response);
                if (! $clean && ! $preserveProviderFailure) {
                    if ($ignoreBadCache) {
                        Log::warning('Ignoring mojibake NIT lookup cache', [
                            'business_id' => $business->id,
                            'nit' => $normalizedNit,
                        ]);
                    } else {
                        throw ValidationException::withMessages([
                            'nit' => 'No se pudo obtener un nombre fiscal limpio para este NIT. La fuente de validación devolvió datos con caracteres inválidos.',
                        ]);
                    }
                }

                $raw = $cache->raw_response;
                if ($clean && (! $preserveProviderFailure || ($cache->provider === 'digifact' && is_array($raw)
                    && DigifactClient::verifiedNitName($raw, $normalizedNit) === trim((string) $cache->name)))) {
                    return [
                        'nit' => $cache->doc_number,
                        'name' => $cache->name,
                        'raw' => $cache->raw_response,
                        'source' => 'cache',
                    ];
                }
            }
        }

        try {
            $result = DigifactClient::forBusiness($business)->lookupNit($normalizedNit, strictIdentity: $preserveProviderFailure);
            $raw = $result['raw'] ?? null;
            $nitResult = self::normalize($result['nit'] ?? $normalizedNit);
            $name = trim((string) ($result['name'] ?? ''));

            if ($name === '') {
                throw new FelException('Digifact no devolvió nombre para el NIT.');
            }

            if (TextEncoding::hasMojibake($name) || TextEncoding::payloadHasMojibake($raw)) {
                throw ValidationException::withMessages([
                    'nit' => 'No se pudo obtener un nombre fiscal limpio para este NIT. La fuente de validación devolvió datos con caracteres inválidos.',
                ]);
            }

            CustomerTaxLookup::query()->updateOrCreate(
                [
                    'business_id' => $business->id,
                    'country' => 'GT',
                    'doc_type' => 'NIT',
                    'doc_number' => $nitResult,
                ],
                [
                    'name' => $name,
                    'provider' => 'digifact',
                    'raw_response' => $raw,
                    'last_lookup_at' => now(),
                ],
            );

            return [
                'nit' => $nitResult,
                'name' => $name,
                'raw' => $raw,
                'source' => 'digifact',
            ];
        } catch (Throwable $exception) {
            if ($preserveProviderFailure) {
                throw $exception;
            }
            Log::warning('Guatemala NIT lookup failed', [
                'business_id' => $business->id,
                'nit' => $normalizedNit,
                'error' => $exception->getMessage(),
            ]);

            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'nit' => self::LOOKUP_ERROR_MESSAGE,
            ]);
        }
    }

    private static function findExistingCustomer(Business $business, string $nit): ?Customer
    {
        return Customer::query()
            ->where('business_id', $business->id)
            ->where('normalized_tax_id', $nit)
            ->where(function ($query) {
                $query->where('doc_type', 'NIT')->orWhereNull('doc_type');
            })
            ->first();
    }

    private static function saveVerifiedCustomer(Business $business, string $nit, string $name, ?array $raw): Customer
    {
        $customer = Customer::findOrCreateByNormalizedTaxId($business, [
            'business_id' => $business->id,
            'name' => $name,
            'doc_type' => 'NIT',
            'doc_number' => $nit,
        ]);
        $address = self::extractResponseValue($raw, ['Direccion', 'DIRECCION', 'direccion', 'Address']);
        $department = self::extractResponseValue($raw, ['DEPARTAMENTO', 'Departamento', 'department']);
        $municipality = self::extractResponseValue($raw, ['MUNICIPIO', 'Municipio', 'municipality']);

        $customer->forceFill([
            'name' => $name,
            'doc_type' => 'NIT',
            'doc_number' => $nit,
            'address' => $address ?: $customer->address,
            'department' => $department ?: $customer->department,
            'municipality' => $municipality ?: $customer->municipality,
            'country' => 'GT',
            'is_final_consumer' => false,
            'name_locked' => true,
            'tax_lookup_payload' => $raw,
            'tax_lookup_verified_at' => now(),
        ])->save();

        return $customer;
    }

    public static function extractAddressParts(?array $payload): array
    {
        return [
            'address' => self::extractResponseValue($payload, ['Direccion', 'DIRECCION', 'direccion', 'Address']),
            'department' => self::extractResponseValue($payload, ['DEPARTAMENTO', 'Departamento', 'department']),
            'municipality' => self::extractResponseValue($payload, ['MUNICIPIO', 'Municipio', 'municipality']),
        ];
    }

    private static function lookupHasMojibake(?string $name, mixed $raw): bool
    {
        return TextEncoding::hasMojibake($name) || TextEncoding::payloadHasMojibake($raw);
    }

    private static function extractResponseValue(?array $payload, array $keys): ?string
    {
        if (! $payload) {
            return null;
        }

        if (isset($payload['RESPONSE']) && is_array($payload['RESPONSE'])) {
            foreach ($payload['RESPONSE'] as $row) {
                if (is_array($row) && ($value = self::extractResponseValue($row, $keys))) {
                    return $value;
                }
            }
        }

        foreach ($payload as $key => $value) {
            if (is_array($value) && ($nested = self::extractResponseValue($value, $keys))) {
                return $nested;
            }

            if (in_array((string) $key, $keys, true) && filled($value) && is_scalar($value)) {
                return trim((string) $value);
            }
        }

        return null;
    }
}
