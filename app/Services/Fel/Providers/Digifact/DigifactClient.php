<?php

namespace App\Services\Fel\Providers\Digifact;

use App\Models\Business;
use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Models\TenantFelSetting;
use App\Services\Fel\FelException;
use App\Services\Fel\FelProviderRejectedException;
use App\Services\Fel\FelIdentityLookupException;
use App\Support\CustomerIdentity;
use App\Support\TextEncoding;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class DigifactClient
{
    private const NIT_NAME_FIELDS = ['Nombre', 'nombre', 'NOMBRE', 'name', 'RAZON_SOCIAL', 'razon_social', 'RazonSocial', 'NombreCompleto'];

    private string $lastTokenSource = 'unknown';
    private array $timings = [];
    private int $tokenRequestCount = 0;

    public function __construct(
        private readonly Business $business,
        private readonly TenantFelSetting $settings,
    ) {
    }

    public static function forBusiness(Business $business, ?TenantFelSetting $settings = null): self
    {
        $settings ??= TenantFelSetting::query()->firstOrCreate(
                ['business_id' => $business->id],
                [
                    'provider' => 'digifact',
                    'environment' => 'test',
                    'enabled' => false,
                    'test_base_url' => config('digifact.test_base_url'),
                    'production_base_url' => config('digifact.production_base_url'),
                ],
            );

        $updates = [];

        if (! filled($settings->test_base_url)) {
            $updates['test_base_url'] = config('digifact.test_base_url');
        }

        if (! filled($settings->production_base_url)) {
            $updates['production_base_url'] = config('digifact.production_base_url');
        }

        if ($updates !== []) {
            $settings->forceFill($updates)->save();
        }

        return new self($business, $settings);
    }

    public function getToken(?TenantFelSetting $settings = null, ?int $posDeadlineNs = null): string
    {
        $started = microtime(true);
        $settings ??= $this->settings;
        $this->ensureGuatemala();
        $this->ensureHasBaseUrl();

        if ($settings->token && $settings->token_expires_at?->gt(now()->addMinutes(2))) {
            $this->lastTokenSource = 'cached';
            $this->addTiming('token_ms', $this->elapsedMilliseconds($started));
            $this->timings['token_source'] = $this->lastTokenSource;

            \App\Support\OperationsLog::bestEffort(fn () => Log::info('Digifact token reused', [
                'business_id' => $this->business->id,
                'environment' => $settings->environment,
                'token_source' => $this->lastTokenSource,
                'token_ms' => $this->timings['token_ms'],
                'expires_at' => $settings->token_expires_at?->toIso8601String(),
            ]));

            return $settings->token;
        }

        $this->tokenRequestCount++;

        if (! $settings->issuer_tax_id || ! $settings->username || ! $settings->password) {
            throw new FelException('Configura NIT emisor, usuario y password de Digifact.');
        }

        \App\Support\OperationsLog::bestEffort(fn () => Log::info('Digifact token request start', [
            'business_id' => $this->business->id,
            'environment' => $settings->environment,
            'base_url' => $this->baseUrl(),
            'endpoint' => $this->endpoint('token'),
            'full_url' => $this->buildUrl($this->endpoint('token')),
        ]));

        $timeout = $this->remainingTimeout((int) config('digifact.token_timeout', 10), $posDeadlineNs);
        $response = Http::connectTimeout($this->connectionTimeout($timeout, $posDeadlineNs))
            ->timeout($timeout)
            ->acceptJson()
            ->asJson()
            ->post($this->buildUrl($this->endpoint('token')), [
                'Username' => $this->digifactUsername($settings),
                'Password' => $settings->password,
            ]);

        if (! $response->successful()) {
            $tokenMs = $this->elapsedMilliseconds($started);

            \App\Support\OperationsLog::bestEffort(fn () => Log::warning('Digifact token request failed', [
                'business_id' => $this->business->id,
                'http_status' => $response->status(),
                'token_ms' => $tokenMs,
                'parsed_json' => $this->safeLogPayload($this->decodedResponse($response, false)),
            ]));

            $message = $this->readableError($response) ?: 'respuesta no legible del proveedor';

            throw new FelException("No se pudo obtener token Digifact: {$message}");
        }

        $payload = $this->decodedResponse($response, false);
        $token = is_string($payload)
            ? trim($payload, " \t\n\r\0\x0B\"")
            : $this->extractToken(is_array($payload) ? $payload : []);

        if (! $token) {
            throw new FelException('Digifact no devolvio token.');
        }

        $settings->forceFill([
            'token' => $token,
            'token_expires_at' => is_array($payload) ? $this->extractTokenExpiration($payload) : now()->addMinutes(50),
            'last_error' => null,
        ])->save();

        $this->lastTokenSource = 'refreshed';
        $this->addTiming('token_ms', $this->elapsedMilliseconds($started));
        $this->timings['token_source'] = $this->lastTokenSource;

        \App\Support\OperationsLog::bestEffort(fn () => Log::info('Digifact token request success', [
            'business_id' => $this->business->id,
            'http_status' => $response->status(),
            'expires_at' => $settings->token_expires_at?->toIso8601String(),
            'token_source' => $this->lastTokenSource,
            'token_ms' => $this->timings['token_ms'],
        ]));

        return $token;
    }

    public function lastTokenSource(): string
    {
        return $this->lastTokenSource;
    }

    public function timingSummary(): array
    {
        return [
            ...$this->timings,
            'token_source' => $this->lastTokenSource,
            'token_refresh_count' => $this->tokenRequestCount,
        ];
    }

    public function lookupNit(string $nit, bool $strictIdentity = false): array
    {
        $this->ensureReadyForCalls();
        $receiverNit = DigifactNit::cleanReceiverNit($nit);

        if ($receiverNit === 'CF') {
            throw new FelException('Ingresa un NIT valido para consultar.');
        }

        $query = $this->sharedLookupQuery($receiverNit);
        $token = $this->getToken();

        if (! $strictIdentity) {
            Log::info('Digifact NIT lookup request', [
                'business_id' => $this->business->id,
                'environment' => $this->settings->environment,
                'base_url' => $this->baseUrl(),
                'endpoint' => $this->endpoint('shared'),
                'full_url' => $this->buildUrl($this->endpoint('shared')),
                'method' => 'GET',
                'has_token' => filled($token),
            ]);
        }

        $started = microtime(true);
        $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))
            ->get($this->buildUrl($this->endpoint('shared')), $query);

        if ($response->status() === 401) {
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))
                ->get($this->buildUrl($this->endpoint('shared')), $query);
        }

        $lookupMs = $this->recordTiming('lookup_ms', $started);
        if (! $strictIdentity) {
            Log::info('Digifact NIT lookup response', [
                'business_id' => $this->business->id,
                'status' => $response->status(),
                'lookup_ms' => $lookupMs,
                'token_source' => $this->lastTokenSource(),
                'parsed_json' => $this->safeLogPayload($this->decodedResponse($response, false)),
            ]);
        }

        if (! $response->successful()) {
            throw new FelException('No se pudo consultar el NIT: '.($this->readableError($response) ?: 'respuesta no legible del proveedor'));
        }

        $payload = $this->decodedResponse($response);

        if (! is_array($payload)) {
            throw new FelException('La respuesta de Digifact no es valida.');
        }

        if (! $this->lookupResponseHasData($payload)) {
            $message = $this->readableErrorFromArray($payload) ?: 'NIT no encontrado o no válido.';

            $reason = ($payload['RESPONSE'] ?? null) === [] && self::isSuccessfulBusinessResponse($payload)
                ? FelIdentityLookupException::NOT_FOUND
                : FelIdentityLookupException::REMOTE_FAILURE;
            throw new FelIdentityLookupException($reason, "No se pudo consultar el NIT: {$message}");
        }

        $name = $strictIdentity
            ? self::verifiedNitName($payload, $receiverNit)
            : $this->extractNitName($payload);

        if ($strictIdentity && $name === null) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::MALFORMED_RESPONSE,
                'Digifact devolvió una respuesta NIT inconsistente.',
            );
        }

        if (! $name) {
            throw new FelException('Digifact respondio correctamente, pero no se encontro el nombre en la respuesta.');
        }

        if (! $strictIdentity) {
            Log::info('Digifact NIT lookup success', [
                'business_id' => $this->business->id,
                'has_name' => true,
            ]);
        }

        return [
            'nit' => $receiverNit,
            'name' => $name,
            'raw' => $payload,
        ];
    }

    public function lookupCui(string $cui): array
    {
        $normalizedCui = CustomerIdentity::normalizeCui($cui);

        if (! CustomerIdentity::isValidCui($normalizedCui)) {
            throw ValidationException::withMessages([
                'cui' => 'El CUI/DPI debe tener 13 dígitos.',
            ]);
        }

        $this->ensureReadyForCalls();
        $query = $this->sharedCuiLookupQuery($normalizedCui);
        $started = microtime(true);

        try {
            $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))
                ->get($this->buildUrl($this->endpoint('shared')), $query);

            if ($response->status() === 401) {
                $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
                $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))
                    ->get($this->buildUrl($this->endpoint('shared')), $query);
            }
        } catch (ConnectionException $exception) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::NETWORK,
                'No se pudo conectar con Digifact para consultar el CUI.',
                $exception,
            );
        } catch (FelException $exception) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::UNAUTHORIZED,
                'Digifact rechazó la autenticación para consultar el CUI.',
                $exception,
            );
        }

        Log::info('Digifact CUI lookup response', [
            'business_id' => $this->business->id,
            'status' => $response->status(),
            'lookup_ms' => $this->recordTiming('lookup_ms', $started),
            'token_source' => $this->lastTokenSource(),
        ]);

        if ($response->status() === 401) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::UNAUTHORIZED,
                'Digifact rechazó la autenticación para consultar el CUI.',
            );
        }

        if (! $response->successful()) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::REMOTE_FAILURE,
                'No se pudo consultar el CUI en Digifact: '.($this->readableError($response) ?: 'respuesta no legible del proveedor'),
            );
        }

        try {
            $payload = $this->decodedResponse($response);
        } catch (FelException $exception) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::MALFORMED_RESPONSE,
                'Digifact devolvió una respuesta CUI no válida.',
                $exception,
            );
        }

        if (! is_array($payload) || ! array_key_exists('RESPONSE', $payload) || ! is_array($payload['RESPONSE'])) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::MALFORMED_RESPONSE,
                'Digifact devolvió una respuesta CUI no válida.',
            );
        }

        if (! self::isSuccessfulBusinessResponse($payload)) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::REMOTE_FAILURE,
                'Digifact rechazó la consulta CUI: '.($this->readableErrorFromArray($payload) ?: 'respuesta no legible del proveedor'),
                responsePayload: $payload,
            );
        }

        if ($payload['RESPONSE'] === []) {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::NOT_FOUND,
                'CUI no encontrado.',
                responsePayload: $payload,
            );
        }

        $record = $payload['RESPONSE'][0] ?? null;
        $returnedCui = is_array($record) ? CustomerIdentity::normalizeCui($record['CUI'] ?? null) : '';
        $name = is_array($record) ? trim((string) ($record['NOMBRE'] ?? '')) : '';
        $status = is_array($record) ? mb_strtoupper(trim((string) ($record['STATUS'] ?? ''))) : '';

        if ($returnedCui !== $normalizedCui || $name === '' || $status === '') {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::MALFORMED_RESPONSE,
                'Digifact devolvió una respuesta CUI incompleta o inconsistente.',
                responsePayload: $payload,
            );
        }

        if ($status !== 'A') {
            throw new FelIdentityLookupException(
                FelIdentityLookupException::INACTIVE,
                'El CUI no está activo.',
                responsePayload: $payload,
            );
        }

        return [
            'cui' => $returnedCui,
            'name' => $name,
            'status' => $status,
            'raw' => $payload,
        ];
    }

    public function debugNitLookup(string $nit, ?array $headerOverrides = null, string $variant = 'actual'): array
    {
        $this->ensureReadyForCalls();
        $receiverNit = DigifactNit::cleanReceiverNit($nit);

        if ($receiverNit === 'CF') {
            throw new FelException('Ingresa un NIT valido para consultar.');
        }

        $query = $this->sharedLookupQuery($receiverNit);
        $timeout = (int) config('digifact.lookup_timeout', 10);
        $response = $this->debugNitLookupRequest($timeout, $headerOverrides)
            ->get($this->buildUrl($this->endpoint('shared')), $query);

        if ($response->status() === 401) {
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $response = $this->debugNitLookupRequest($timeout, $headerOverrides)
                ->get($this->buildUrl($this->endpoint('shared')), $query);
        }

        $contentType = (string) $response->header('Content-Type', '');
        $rawBody = $response->body();
        $normalized = TextEncoding::normalizeResponseBody($rawBody, $contentType);
        $body = trim($normalized['body']);
        $rawNameFragment = $this->rawBodyFragmentAroundNameMarker($rawBody);
        $normalizedNameFragment = TextEncoding::normalizeResponseBody($rawNameFragment['fragment'], $contentType);
        $nameFragmentText = trim($normalizedNameFragment['body']);
        $payload = null;
        $jsonError = null;

        if ($body !== '') {
            try {
                $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                $jsonError = $exception->getMessage();
            }
        }

        $extractedName = is_array($payload) ? $this->extractNitName($payload) : null;

        return [
            'external_called' => true,
            'variant' => $variant,
            'nit' => $receiverNit,
            'request_method' => 'GET',
            'request_url' => $this->buildUrl($this->endpoint('shared')),
            'request_transport' => 'query_params',
            'request_headers' => $this->debugNitLookupReportHeaders($headerOverrides),
            'http_status' => $response->status(),
            'successful' => $response->successful(),
            'content_type' => $contentType,
            'body_encoding' => $normalized['encoding'],
            'body_converted' => $normalized['converted'],
            'body_valid_utf8_before' => $normalized['valid_utf8_before'],
            'json_error' => $jsonError,
            'response_has_data' => is_array($payload) ? $this->lookupResponseHasData($payload) : false,
            'extracted_name' => $extractedName,
            'extracted_name_diagnostics' => TextEncoding::stringDiagnostics($extractedName),
            'extracted_name_has_mojibake' => TextEncoding::hasMojibake($extractedName),
            'extracted_name_contains_u_fffd' => str_contains((string) $extractedName, "\xEF\xBF\xBD"),
            'payload_has_mojibake' => TextEncoding::payloadHasMojibake($payload),
            'raw_body_contains_u_fffd_bytes' => str_contains($rawBody, "\xEF\xBF\xBD"),
            'raw_body_contains_literal_u00_escape' => str_contains(strtolower($rawBody), '\\u00'),
            'nombre_marker_position' => $rawNameFragment['position'],
            'nombre_raw_fragment_text' => $nameFragmentText,
            'nombre_raw_fragment_hex' => TextEncoding::hexBytes($rawNameFragment['fragment']),
            'nombre_raw_fragment_codepoints' => TextEncoding::codepoints($nameFragmentText),
            'body_preview' => mb_substr(trim(strip_tags($body)), 0, 500),
            'raw' => $payload,
        ];
    }

    public function debugNitLookupCharsetVariants(string $nit): array
    {
        $results = [];

        foreach ($this->nitLookupCharsetHeaderVariants() as $variant) {
            $results[] = $this->debugNitLookup($nit, $variant['headers'], $variant['key']);
        }

        return $results;
    }

    public function certify(array $payload, string $format = 'XML', ?\Closure $beforeSend = null, ?int $posDeadlineNs = null): array
    {
        $this->ensureReadyForCalls();

        \App\Support\OperationsLog::bestEffort(fn () => Log::info('Digifact certification request sent', [
            'business_id' => $this->business->id,
            'environment' => $this->settings->environment,
            'endpoint' => $this->endpoint('certify_invoice'),
            'full_url' => $this->buildUrl($this->endpoint('certify_invoice')),
            'method' => 'POST',
            'format' => $format,
        ]));

        return $this->postCertification($this->endpoint('certify_invoice'), $payload, [
            'TAXID' => $this->issuerTaxId(),
            'USERNAME' => $this->settings->username,
            'FORMAT' => $format,
        ], (int) config('digifact.certification_timeout', 20), $beforeSend, $posDeadlineNs);
    }

    public function findDocumentByInternalReference(
        TenantFelSetting $settings,
        string $internalReference,
        Carbon|string $issuedAt,
        bool $preserveEmptyEnvelope = false,
    ): array {
        $this->ensureReadyForCalls();

        $issuedDate = $issuedAt instanceof Carbon
            ? $issuedAt->copy()->timezone('America/Guatemala')->format('Y-m-d\TH:i:s')
            : trim($issuedAt);

        $query = [
            'COUNTRY' => 'GT',
            'TAXID' => DigifactNit::padIssuerNitForApi($settings->issuer_tax_id),
            'DATA1' => 'SHARED_GETDTEINFO_BY_INTERNALID',
            'DATA2' => "REFERENCIA_INTERNA|{$internalReference}|ISSUEDDATE|{$issuedDate}",
            'USERNAME' => $settings->username,
        ];

        Log::info('Digifact internal reference reconciliation request', [
            'business_id' => $this->business->id,
            'environment' => $settings->environment,
            'endpoint' => $this->endpoint('shared'),
            'full_url' => $this->buildUrl($this->endpoint('shared')),
            'method' => 'GET',
        ]);

        $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))->get($this->buildUrl($this->endpoint('shared')), $query);

        if ($response->status() === 401) {
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))->get($this->buildUrl($this->endpoint('shared')), $query);
        }

        Log::info('Digifact internal reference reconciliation response', [
            'business_id' => $this->business->id,
            'status' => $response->status(),
            'token_source' => $this->lastTokenSource(),
            'parsed_json' => $this->safeLogPayload($this->decodedResponse($response, false)),
        ]);

        if (! $response->successful()) {
            throw new FelException($this->readableError($response) ?: 'No se pudo consultar la referencia interna en Digifact.');
        }

        $payload = $this->decodedResponse($response);

        if (! is_array($payload) || $payload === []) {
            throw new FelException('La respuesta de Digifact no es valida.');
        }

        if ($this->isConfirmedInternalReferenceNotFound($payload)) {
            return $preserveEmptyEnvelope ? $payload : [];
        }

        if (! self::isSuccessfulBusinessResponse($payload)
            || $this->hasTechnicalFiscalError($payload) || ! $this->lookupResponseHasData($payload)) {
            throw new FelException('Digifact devolvió un resultado no concluyente por referencia interna.', responsePayload: $payload);
        }

        return $payload;
    }

    public function dailyAcknowledgements(TenantFelSetting $settings, string $localDate): array
    {
        $this->ensureReadyForCalls();
        $query = [
            'COUNTRY' => 'GT',
            'TAXID' => DigifactNit::padIssuerNitForApi($settings->issuer_tax_id),
            'DATA1' => 'SHARED_GETREPORTDAILYACUSES',
            'DATA2' => "FECHA|{$localDate}",
            'USERNAME' => $settings->username,
        ];
        $url = $this->buildUrl($this->endpoint('shared'));
        $timeout = (int) config('digifact.lookup_timeout', 10);
        $response = $this->authorizedRequest($timeout)->get($url, $query);
        if ($response->status() === 401) {
            $settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $response = $this->authorizedRequest($timeout)->get($url, $query);
        }

        $payload = $this->decodedResponse($response, false);
        if (! $response->successful() || ! is_array($payload)
            || $this->hasTechnicalFiscalError($payload) || ! self::isSuccessfulBusinessResponse($payload)
            || (string) data_get($payload, 'REQUEST_DATA.0.Respuesta') !== '1'
            || (string) data_get($payload, 'REQUEST_DATA.0.Codigo') !== '1'
            || ! is_array($payload['RESPONSE'] ?? null) || ! array_is_list($payload['RESPONSE'])) {
            throw new FelException('Digifact no devolvió un reporte diario válido.');
        }

        return $payload;
    }

    public function cancel(array $payload, ?array &$diagnostics = null): array
    {
        if (! config('digifact.cancel_invoice_enabled')) {
            throw new FelException('El envío de anulaciones FEL está desactivado.');
        }
        $this->ensureReadyForCalls();

        Log::info('Digifact cancellation request sent', [
            'business_id' => $this->business->id,
            'environment' => $this->settings->environment,
            'endpoint' => $this->endpoint('cancel_invoice'),
            'full_url' => $this->buildUrl($this->endpoint('cancel_invoice')),
            'method' => 'POST',
        ]);

        return $this->postCancellation($payload, $diagnostics);
    }

    public function getDocument(ElectronicDocument|Sale $document, string $format): array|string
    {
        $this->ensureReadyForCalls();
        $authNumber = $document instanceof Sale ? $document->fel_uuid : $document->uuid;

        Log::info('Digifact GetDocument request sent', [
            'business_id' => $this->business->id,
            'environment' => $this->settings->environment,
            'endpoint' => $this->endpoint('get_document'),
            'full_url' => $this->buildUrl($this->endpoint('get_document')),
            'method' => 'GET',
            'format_requested' => strtoupper($format),
        ]);

        $started = microtime(true);
        $timeout = strtoupper($format) === 'HTML'
            ? (int) config('digifact.document_timeout', 15)
            : (int) config('digifact.certification_timeout', 20);
        $response = $this->authorizedDownloadRequest($timeout)
            ->get($this->buildUrl($this->endpoint('get_document')), [
                'AUTHNUMBER' => $authNumber,
                'TAXID' => $this->issuerTaxId(),
                'FORMAT' => strtoupper($format),
                'USERNAME' => $this->settings->username,
            ]);

        if ($response->status() === 401) {
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $response = $this->authorizedDownloadRequest($timeout)
                ->get($this->buildUrl($this->endpoint('get_document')), [
                    'AUTHNUMBER' => $authNumber,
                    'TAXID' => $this->issuerTaxId(),
                    'FORMAT' => strtoupper($format),
                    'USERNAME' => $this->settings->username,
                ]);
        }

        $contentType = (string) $response->header('Content-Type', '');
        $responseBody = ltrim($response->body());
        $looksJson = str_contains(mb_strtolower($contentType), 'application/json')
            || str_starts_with($responseBody, '{')
            || str_starts_with($responseBody, '[');
        $documentTimingKey = 'get_document_'.strtolower($format).'_ms';
        $documentMs = $this->recordTiming($documentTimingKey, $started);
        $this->timings['get_document_'.strtolower($format).'_http_status'] = $response->status();

        Log::info('Digifact GetDocument response received', [
            'business_id' => $this->business->id,
            'endpoint' => $this->endpoint('get_document'),
            'http_status' => $response->status(),
            'format_requested' => strtoupper($format),
            'content_type' => $contentType,
            'token_source' => $this->lastTokenSource(),
            $documentTimingKey => $documentMs,
            'response_kind' => $looksJson ? 'json' : 'document',
            'parsed_json' => $looksJson ? $this->safeLogPayload($this->decodedResponse($response, false)) : null,
        ]);

        if (! $response->successful()) {
            throw new FelException($this->readableError($response) ?: 'No se pudo obtener el documento certificado.');
        }

        $body = $response->body();
        $contentType = (string) $response->header('Content-Type', '');

        if (str_contains(mb_strtolower($contentType), 'application/pdf') || str_starts_with($body, '%PDF')) {
            return [
                'content_type' => $contentType ?: 'application/pdf',
                'body_base64' => base64_encode($body),
            ];
        }

        $trimmedBody = ltrim($body);
        $lowerContentType = mb_strtolower($contentType);
        $lowerTrimmedBody = mb_strtolower($trimmedBody);

        if (str_contains($lowerContentType, 'text/html')
            || str_starts_with($lowerTrimmedBody, '<!doctype html')
            || str_starts_with($lowerTrimmedBody, '<html')
            || str_contains($lowerTrimmedBody, '<body')
            || str_contains($lowerContentType, 'xml')
            || str_starts_with($trimmedBody, '<?xml')
        ) {
            return $body;
        }

        return $this->decodedResponse($response, false) ?? $body;
    }

    public function testConnection(): void
    {
        $this->ensureGuatemala();
        $this->ensureHasBaseUrl();
        $this->getToken();
    }

    public function configurationDiagnostics(): array
    {
        return [
            'business_id' => $this->business->id,
            'business_country' => $this->business->country,
            'has_fel_settings' => $this->settings->exists,
            'enabled' => $this->settings->enabled,
            'provider' => $this->settings->provider,
            'environment' => $this->settings->environment,
            'has_issuer_tax_id' => filled($this->settings->issuer_tax_id),
            'has_username' => filled($this->settings->username),
            'has_password' => filled($this->settings->password),
            'has_test_base_url' => filled($this->settings->test_base_url),
            'has_production_base_url' => filled($this->settings->production_base_url),
            'configured' => $this->settings->isConfigured(),
            'missing_fields' => $this->settings->missingConfigurationFields(),
            'active_base_url' => $this->settings->baseUrl(),
        ];
    }

    public function debugLookupNit(string $nit): array
    {
        $diagnostics = $this->configurationDiagnostics();

        if (! $this->settings->isConfigured()) {
            return [
                'diagnostics' => $diagnostics,
                'configuration_error' => $this->settings->configurationErrorMessage(),
            ];
        }

        $this->ensureReadyForCalls();
        $receiverNit = DigifactNit::cleanReceiverNit($nit);
        $query = $this->sharedLookupQuery($receiverNit);

        $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))->get($this->buildUrl($this->endpoint('shared')), $query);

        if ($response->status() === 401) {
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $response = $this->authorizedRequest((int) config('digifact.lookup_timeout', 10))->get($this->buildUrl($this->endpoint('shared')), $query);
        }

        $parsed = $this->decodedResponse($response);

        return [
            'diagnostics' => $diagnostics,
            'settings' => [
                'business_id' => $this->business->id,
                'country' => $this->business->country,
                'provider' => $this->settings->provider,
                'environment' => $this->settings->environment,
                'enabled' => $this->settings->enabled,
                'base_url' => $this->baseUrl(),
                'issuer_tax_id_padded' => $this->issuerTaxId(),
                'username' => $this->settings->username,
                'has_token' => filled($this->settings->fresh()->token),
                'token_expires_at' => $this->settings->fresh()->token_expires_at?->toIso8601String(),
            ],
            'request' => [
                'url' => $this->buildUrl($this->endpoint('shared')).'?'.http_build_query($query),
                'query' => $query,
            ],
            'response' => [
                'status' => $response->status(),
                'raw_body' => $response->body(),
                'parsed' => $parsed,
            ],
            'extracted_name' => is_array($parsed) ? $this->extractNitName($parsed) : null,
            'readable_error' => is_array($parsed) ? $this->readableErrorFromArray($parsed) : $this->readableError($response),
        ];
    }

    private function postCertification(string $endpoint, array $payload, array $query, int $timeout, ?\Closure $beforeSend, ?int $posDeadlineNs): array
    {
        $started = microtime(true);
        $url = $this->buildUrl($endpoint);
        $request = $this->authorizedRequest($timeout, $posDeadlineNs);
        $beforeSend?->__invoke();
        $response = $request->post($url.'?'.http_build_query($query), $payload);

        if ($response->status() === 401) {
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
        }

        $requestMs = $this->recordTiming('certification_ms', $started);
        $this->timings['certification_http_status'] = $response->status();
        $this->timings['certification_http_request_count'] = 1;

        \App\Support\OperationsLog::bestEffort(fn () => Log::info('Digifact response received', [
            'business_id' => $this->business->id,
            'endpoint' => $endpoint,
            'full_url' => $url,
            'method' => 'POST',
            'http_status' => $response->status(),
            'format_requested' => $query['FORMAT'] ?? null,
            'token_source' => $this->lastTokenSource(),
            'certification_ms' => $requestMs,
            'parsed_json' => $this->safeLogPayload($this->decodedResponse($response, false)),
        ]));

        if (! $response->successful()) {
            $payload = $this->decodedResponse($response, false);

            if ($response->clientError() && ! in_array($response->status(), [401, 403, 408, 429], true)
                && is_array($payload) && $this->hasExplicitCertificationRejection($payload)) {
                throw new FelProviderRejectedException(
                    $this->readableErrorFromArray($payload) ?: 'Digifact rechazo la solicitud.',
                    responsePayload: $payload,
                );
            }

            throw new FelException(
                $this->readableError($response) ?: 'Digifact rechazo la solicitud.',
                responsePayload: is_array($payload) ? $payload : null,
            );
        }

        $data = $this->decodedResponse($response);

        if (! is_array($data)) {
            throw new FelException('La respuesta de Digifact no es valida.');
        }

        if ($this->hasTechnicalFiscalError($data) || ! self::isSuccessfulBusinessResponse($data)) {
            $message = $this->readableErrorFromArray($data) ?: 'Digifact no confirmó el resultado de la certificación.';
            throw $this->hasExplicitCertificationRejection($data)
                ? new FelProviderRejectedException($message, responsePayload: $data)
                : new FelException($message, responsePayload: $data);
        }

        return $data;
    }

    /**
     * CancelFelGT has a distinct REST contract. A transport-successful response
     * requires the invoice service to match the response to the requested DTE.
     */
    private function postCancellation(array $payload, ?array &$diagnostics): array
    {
        $started = microtime(true);
        $endpoint = $this->endpoint('cancel_invoice');
        $url = $this->buildUrl($endpoint);
        $timeout = (int) config('digifact.certification_timeout', 20);
        $authorization = $this->authorizedRequest($timeout);
        $diagnostics = ['posts' => [['number' => 1, 'http_status' => null]]];
        $response = $authorization->post($url, $payload);
        $diagnostics['posts'][0]['http_status'] = $diagnostics['http_status'] = $response->status();

        if ($response->status() === 401) {
            $body = $this->decodedResponse($response, false);
            if (is_array($body) && (DigifactCancellationResponse::hasAlreadyCancelledSignal($body)
                || array_intersect(['codigo', 'autorizacion', 'uuid'], array_map('strtolower', array_keys($body))))) {
                throw new FelException('La respuesta de autenticación contiene datos fiscales contradictorios.', responsePayload: $body);
            }
            $this->settings->forceFill(['token' => null, 'token_expires_at' => null])->save();
            $authorization = $this->authorizedRequest($timeout);
            if (! config('digifact.cancel_invoice_enabled')) {
                throw new FelException('El envío de anulaciones FEL está desactivado.');
            }
            $diagnostics['posts'][] = ['number' => 2, 'http_status' => null, 'after' => 'http_401'];
            $response = $authorization->post($url, $payload);
            $diagnostics['posts'][1]['http_status'] = $diagnostics['http_status'] = $response->status();
        }

        $cancellationMs = $this->recordTiming('cancellation_ms', $started);
        $this->timings['cancellation_http_status'] = $response->status();
        $decoded = $this->decodedResponse($response, false);
        $diagnostics['invalid_response'] = ! is_array($decoded);

        Log::info('Digifact cancellation response received', [
            'business_id' => $this->business->id,
            'endpoint' => $endpoint,
            'http_status' => $response->status(),
            'token_source' => $this->lastTokenSource(),
            'cancellation_ms' => $cancellationMs,
            'parsed_json' => $this->safeLogPayload($decoded),
        ]);

        if (! $response->successful()) {
            if (is_array($decoded) && DigifactCancellationResponse::hasAlreadyCancelledSignal($decoded)) {
                throw new FelException('Digifact informa que el documento ya está anulado. Se requiere verificar su identidad fiscal para completar la conciliación.', responsePayload: $decoded);
            }
            if (DigifactCancellationResponse::isRejectionHttpStatus($response->status())
                && is_array($decoded) && $this->hasExplicitCancellationRejection($decoded)) {
                throw new FelProviderRejectedException(
                    $this->readableErrorFromArray($decoded) ?: 'Digifact rechazó la anulación.',
                    responsePayload: $decoded,
                );
            }

            throw new FelException(
                $this->readableError($response) ?: 'No se pudo confirmar la anulación en Digifact.',
                responsePayload: is_array($decoded) ? $decoded : null,
            );
        }

        $data = $this->decodedResponse($response);

        if (! is_array($data)) {
            throw new FelException('Digifact devolvió una respuesta de anulación no válida.');
        }

        $code = DigifactCancellationResponse::code($data);
        if ($code === null) {
            throw new FelException('Digifact no confirmó explícitamente la anulación.', responsePayload: $data);
        }

        if (DigifactCancellationResponse::hasAlreadyCancelledSignal($data)) {
            if (! DigifactCancellationResponse::confirms($data, (string) ($payload['Autorizacion'] ?? ''))) {
                throw new FelException('El aviso de documento previamente anulado no identifica inequívocamente este DTE.', responsePayload: $data);
            }

            return $data;
        }
        if ($code === '1') {
            return $data;
        }

        throw new FelProviderRejectedException(
            $this->readableErrorFromArray($data) ?: 'Digifact rechazó la anulación.',
            responsePayload: $data,
        );
    }

    private function hasExplicitCancellationRejection(array $payload): bool
    {
        $code = DigifactCancellationResponse::code($payload);

        return $code !== null && $code !== '1';
    }

    private function remainingTimeout(int $configured, ?int $posDeadlineNs): int|float
    {
        if ($posDeadlineNs === null) {
            return $configured;
        }
        $remaining = ($posDeadlineNs - hrtime(true)) / 1_000_000_000;
        if ($remaining < 0.001) {
            throw new FelException('Se agotó el tiempo de certificación del POS. La operación requiere verificación.');
        }

        return $configured > 0 ? min($configured, $remaining) : $remaining;
    }

    private function connectionTimeout(int|float $timeout, ?int $posDeadlineNs): int|float
    {
        $configured = (int) config('digifact.connect_timeout', 5);

        return $posDeadlineNs === null ? $configured : ($configured > 0 ? min($configured, $timeout) : $timeout);
    }

    private function authorizedRequest(int $timeout = 10, ?int $posDeadlineNs = null)
    {
        $token = $this->getToken(null, $posDeadlineNs);
        $timeout = $this->remainingTimeout($timeout, $posDeadlineNs);

        return Http::connectTimeout($this->connectionTimeout($timeout, $posDeadlineNs))
            ->timeout($timeout)
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'Authorization' => $token,
                'Content-Type' => 'application/json',
            ]);
    }

    private function debugNitLookupRequest(int $timeout, ?array $headerOverrides)
    {
        if ($headerOverrides === null) {
            return $this->authorizedRequest($timeout);
        }

        return Http::connectTimeout((int) config('digifact.connect_timeout', 5))
            ->timeout($timeout)
            ->withHeaders([
                ...$headerOverrides,
                'Authorization' => $this->getToken(),
            ]);
    }

    private function debugNitLookupReportHeaders(?array $headerOverrides): array
    {
        $headers = $headerOverrides ?? [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        return [
            ...$headers,
            'Accept-Charset' => $headers['Accept-Charset'] ?? '(none)',
            'Authorization' => 'present',
        ];
    }

    private function nitLookupCharsetHeaderVariants(): array
    {
        return [
            [
                'key' => 'actual',
                'headers' => null,
            ],
            [
                'key' => 'utf8_content_type',
                'headers' => [
                    'Accept' => 'application/json',
                    'Accept-Charset' => 'UTF-8',
                    'Content-Type' => 'application/json; charset=UTF-8',
                ],
            ],
            [
                'key' => 'utf8_accept',
                'headers' => [
                    'Accept' => 'application/json; charset=UTF-8',
                    'Accept-Charset' => 'UTF-8',
                    'Content-Type' => 'application/json',
                ],
            ],
            [
                'key' => 'iso_8859_1',
                'headers' => [
                    'Accept' => 'application/json',
                    'Accept-Charset' => 'ISO-8859-1',
                    'Content-Type' => 'application/json',
                ],
            ],
            [
                'key' => 'windows_1252',
                'headers' => [
                    'Accept' => 'application/json',
                    'Accept-Charset' => 'Windows-1252',
                    'Content-Type' => 'application/json',
                ],
            ],
        ];
    }

    private function authorizedDownloadRequest(int $timeout = 15)
    {
        return Http::connectTimeout((int) config('digifact.connect_timeout', 5))
            ->timeout($timeout)
            ->accept('*/*')
            ->withHeaders([
                'Authorization' => $this->getToken(),
            ]);
    }

    private function endpoint(string $key): string
    {
        return ltrim((string) config("digifact.endpoints.{$key}"), '/');
    }

    private function sharedLookupQuery(string $receiverNit): array
    {
        return [
            'COUNTRY' => 'GT',
            'TAXID' => $this->issuerTaxId(),
            'DATA1' => 'SHARED_GETINFONITcom',
            'DATA2' => "NIT|{$receiverNit}",
            'USERNAME' => $this->settings->username,
        ];
    }

    private function sharedCuiLookupQuery(string $cui): array
    {
        return [
            'COUNTRY' => 'GT',
            'TAXID' => $this->issuerTaxId(),
            'DATA1' => 'SHARED_GETINFOCUI',
            'DATA2' => "CUI|{$cui}",
            'USERNAME' => $this->settings->username,
        ];
    }

    private function baseUrl(): string
    {
        return rtrim((string) $this->settings->baseUrl(), '/');
    }

    private function buildUrl(string $path): string
    {
        $base = $this->baseUrl();
        $path = ltrim($path, '/');

        if (str_ends_with($base, '/api') && str_starts_with($path, 'api/')) {
            $path = substr($path, 4);
        }

        return $base.'/'.$path;
    }

    private function issuerTaxId(): string
    {
        return DigifactNit::padIssuerNitForApi($this->settings->issuer_tax_id);
    }

    private function digifactUsername(TenantFelSetting $settings): string
    {
        return 'GT.'.$this->issuerTaxId().'.'.$settings->username;
    }

    private function ensureReadyForCalls(): void
    {
        $this->ensureGuatemala();

        if (! $this->settings->isConfigured()) {
            throw new FelException($this->settings->configurationErrorMessage());
        }
    }

    private function ensureGuatemala(): void
    {
        if ($this->business->country !== 'GT') {
            throw new FelException('La facturacion electronica FEL esta disponible solo para Guatemala.');
        }
    }

    private function ensureHasBaseUrl(): void
    {
        if (! $this->settings->baseUrl()) {
            throw new FelException('La URL de Digifact no esta configurada.');
        }
    }

    private function extractToken(array $payload): ?string
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $token = $this->extractToken($value);

                if ($token) {
                    return $token;
                }
            }

            if (in_array((string) $key, ['Token', 'token', 'TOKEN', 'access_token', 'Authorization'], true)
                && filled($value)
                && is_scalar($value)
            ) {
                return (string) $value;
            }
        }

        return null;
    }

    private function extractTokenExpiration(array $payload): Carbon
    {
        foreach (['Expiration', 'expiration', 'Expires', 'expires', 'expires_at'] as $key) {
            if (! empty($payload[$key]) && is_scalar($payload[$key])) {
                try {
                    return Carbon::parse((string) $payload[$key]);
                } catch (\Throwable) {
                    break;
                }
            }
        }

        return now()->addMinutes(50);
    }

    private function elapsedMilliseconds(float $started): float
    {
        return round((microtime(true) - $started) * 1000, 2);
    }

    private function addTiming(string $key, float $milliseconds): void
    {
        $this->timings[$key] = round((float) ($this->timings[$key] ?? 0) + $milliseconds, 2);
    }

    private function recordTiming(string $key, float $started): float
    {
        $duration = $this->elapsedMilliseconds($started);
        $this->timings[$key] = $duration;

        return $duration;
    }

    private function lookupResponseHasData(array $payload): bool
    {
        if (! array_key_exists('RESPONSE', $payload)) {
            return true;
        }

        $response = $payload['RESPONSE'];

        return is_array($response) && count($response) > 0;
    }

    public function isConfirmedInternalReferenceNotFound(array $payload): bool
    {
        $requestData = $payload['REQUEST_DATA'] ?? null;
        $response = $payload['RESPONSE'] ?? null;

        if (! is_array($requestData) || ! array_is_list($requestData) || ! is_array($response) || $response !== []) {
            return false;
        }

        $result = $requestData[0] ?? null;

        return count($requestData) === 1 && is_array($result)
            && self::isSuccessfulBusinessResponse($payload)
            && ! $this->hasTechnicalFiscalError($payload)
            && (string) ($result['Respuesta'] ?? '') === '1'
            && (string) ($result['Codigo'] ?? '') === '1';
    }

    public static function verifiedNitName(array $payload, string $expectedNit): ?string
    {
        if (! self::isSuccessfulBusinessResponse($payload)) {
            return null;
        }

        $record = $payload;
        if (array_key_exists('RESPONSE', $payload)) {
            $records = $payload['RESPONSE'];
            if (! is_array($records) || count($records) !== 1 || ! is_array($records[0] ?? null)) {
                return null;
            }
            $record = $records[0];
        }

        // The returned identity and name must come from the same record.
        $matchedNit = false;
        $name = null;
        foreach ($record as $field => $value) {
            if (strtoupper((string) $field) === 'NIT') {
                if ((! is_string($value) && ! is_int($value)) || CustomerIdentity::normalizeTaxId($value) !== $expectedNit) {
                    return null;
                }
                $matchedNit = true;
            }

            if (in_array($field, self::NIT_NAME_FIELDS, true) && is_string($value) && trim($value) !== '') {
                $candidate = trim($value);
                if ($name !== null && $name !== $candidate) {
                    return null;
                }
                $name = $candidate;
            }
        }

        return $matchedNit && $name ? $name : null;
    }

    private function extractNitName(array $payload): ?string
    {
        if (isset($payload['RESPONSE']) && is_array($payload['RESPONSE'])) {
            foreach ($payload['RESPONSE'] as $row) {
                if (is_array($row) && ($name = $this->extractNitName($row))) {
                    return $name;
                }
            }
        }

        foreach ($payload as $key => $rawValue) {
            if ((string) $key === 'REQUEST_DATA') {
                continue;
            }

            if (is_array($rawValue)) {
                $name = $this->extractNitName($rawValue);

                if ($name) {
                    return $name;
                }
            }

            if (in_array((string) $key, [...self::NIT_NAME_FIELDS, 'ResponseData1', 'ResponseDATA1', 'RESPONSE_DATA1'], true)
                && filled($rawValue)
                && is_scalar($rawValue)
            ) {
                $value = trim((string) $rawValue);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    private static function isSuccessfulBusinessResponse(array $payload): bool
    {
        $code = self::businessResponseCode($payload);

        return $code === null || in_array($code, ['1', '200'], true);
    }

    /**
     * A structured provider response with an explicit non-success business code
     * proves that Digifact rejected the NUC before fiscal authorization. Transport
     * failures and unstructured HTTP errors remain ambiguous.
     */
    private function hasExplicitCertificationRejection(array $payload): bool
    {
        $code = self::businessResponseCode($payload);

        $message = $this->readableErrorFromArray($payload);

        return $code !== null
            && ! $this->hasTechnicalFiscalError($payload)
            && ! in_array($code, ['1', '200'], true)
            && ! preg_match('/^(?:401|403|408|409|429|5\d{2})$/D', $code)
            && filled($message)
            && ! preg_match('/\b(?:timeout|temporal|no disponible|error interno|internal error|duplicad[ao]|duplicate|ya existe|ya fue certificad[ao])\b/iu', $message);
    }

    private function hasTechnicalFiscalError(array $payload): bool
    {
        return $this->technicalFiscalErrorCodes($payload) !== [];
    }

    private function technicalFiscalErrorCodes(array $payload): array
    {
        $rows = [$payload, data_get($payload, 'REQUEST_DATA.0'), data_get($payload, 'RESPONSE.0')];
        $codes = [];
        foreach (array_filter($rows, 'is_array') as $row) {
            foreach ($row as $key => $value) {
                if (is_scalar($value)
                    && in_array(strtolower((string) $key), ['codeerror', 'codigo', 'code', 'error', 'mensaje', 'message', 'descripcion', 'description', 'descerror', 'descriptionglobal', 'messageglobal'], true)
                    && preg_match_all('/\b(?:INT-002|5024)\b/i', (string) $value, $matches)) {
                    foreach ($matches[0] as $code) {
                        $codes[strtoupper($code)] = true;
                    }
                }
            }
        }

        return array_keys($codes);
    }

    private static function businessResponseCode(array $payload): ?string
    {
        foreach (['Codigo', 'codigo', 'Code', 'code'] as $key) {
            $value = $payload[$key] ?? null;

            if (is_scalar($value) && filled($value)) {
                return trim((string) $value);
            }
        }

        if (! isset($payload['REQUEST_DATA']) || ! is_array($payload['REQUEST_DATA'])) {
            return null;
        }

        $successfulCode = null;
        foreach ($payload['REQUEST_DATA'] as $row) {
            if (! is_array($row)) {
                continue;
            }

            foreach (['Codigo', 'codigo', 'Code', 'code'] as $key) {
                $value = $row[$key] ?? null;

                if (is_scalar($value) && filled($value)) {
                    $code = trim((string) $value);

                    if (! in_array($code, ['1', '200'], true)) {
                        return $code;
                    }

                    $successfulCode ??= $code;
                }
            }
        }

        return $successfulCode;
    }

    private function readableError(Response $response): ?string
    {
        if ($response->status() === 401) {
            return 'Credenciales Digifact inválidas o token vencido.';
        }

        if ($response->status() === 403) {
            return 'No tienes autorización para consultar Digifact.';
        }

        if ($response->status() === 404) {
            return 'No se encontro el servicio de Digifact. Verifica URL, ambiente y endpoint configurado.';
        }

        if ($response->status() >= 500) {
            return 'Digifact no respondió correctamente. Intenta nuevamente.';
        }

        $json = $this->decodedResponse($response, false);

        if (is_array($json)) {
            return $this->readableErrorFromArray($json);
        }

        $body = trim(strip_tags($response->body()));

        return $body !== '' ? mb_substr($body, 0, 500) : null;
    }

    private function readableErrorFromArray(array $payload): ?string
    {
        if (isset($payload['REQUEST_DATA']) && is_array($payload['REQUEST_DATA'])) {
            foreach ($payload['REQUEST_DATA'] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $parts = [];

                foreach (['Mensaje', 'Descripcion', 'Codigo'] as $key) {
                    if (filled($row[$key] ?? null) && is_scalar($row[$key])) {
                        $parts[] = (string) $row[$key];
                    }
                }

                if ($parts !== []) {
                    $message = implode(' - ', $parts);

                    return str_contains(mb_strtolower($message), 'nit')
                        ? 'NIT no encontrado o no válido.'
                        : $message;
                }
            }
        }

        foreach ($payload as $key => $value) {
            if (in_array((string) $key, ['Mensaje', 'mensaje', 'message', 'Error', 'error', 'Descripcion', 'descripcion', 'Codigo', 'codigo', 'CodigosSAT'], true)
                && filled($value)
            ) {
                return is_scalar($value) ? (string) $value : json_encode($value);
            }

            if (is_array($value)) {
                $message = $this->readableErrorFromArray($value);

                if ($message) {
                    return $message;
                }
            }
        }

        return null;
    }

    private function safeLogPayload(array|string|null $payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        $code = self::businessResponseCode($payload);
        $technicalCodes = $this->technicalFiscalErrorCodes($payload);

        return [
            'business_code' => $code !== null && preg_match('/^(?:\d{1,4}|[A-Z]{2,5}-\d{1,4})$/D', $code) ? $code : null,
            'has_response' => array_key_exists('RESPONSE', $payload),
            'technical_error' => $technicalCodes !== [],
            'technical_codes' => $technicalCodes,
        ];
    }

    private function rawBodyFragmentAroundNameMarker(string $body): array
    {
        $position = null;

        foreach (['"NOMBRE"', '"Nombre"', '"nombre"', 'NOMBRE', 'Nombre', 'nombre'] as $marker) {
            $candidate = strpos($body, $marker);

            if ($candidate !== false && ($position === null || $candidate < $position)) {
                $position = $candidate;
            }
        }

        if ($position === null) {
            return [
                'position' => null,
                'fragment' => substr($body, 0, 240),
            ];
        }

        return [
            'position' => $position,
            'fragment' => substr($body, max(0, $position - 80), 240),
        ];
    }

    private function decodedResponse(Response $response, bool $throwOnInvalid = true): array|string|null
    {
        $contentType = (string) $response->header('Content-Type', '');
        $normalized = TextEncoding::normalizeResponseBody($response->body(), $contentType);
        $body = trim($normalized['body']);

        if ($body === '') {
            return null;
        }

        $looksJson = str_contains(mb_strtolower($contentType), 'application/json')
            || str_starts_with($body, '{')
            || str_starts_with($body, '[');

        if (! $looksJson) {
            $preview = mb_substr(trim(strip_tags($body)), 0, 500);

            Log::warning('Digifact returned non-JSON response', [
                'business_id' => $this->business->id,
                'status' => $response->status(),
                'content_type' => $contentType,
                'body_encoding' => $normalized['encoding'],
                'body_converted' => $normalized['converted'],
            ]);

            if ($throwOnInvalid) {
                throw new FelException('Digifact devolvió una respuesta no válida. Verifica la configuración FEL o intenta nuevamente.');
            }

            return $preview !== '' ? $preview : null;
        }

        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            Log::warning('Digifact JSON parse failed', [
                'business_id' => $this->business->id,
                'status' => $response->status(),
                'content_type' => $contentType,
                'body_encoding' => $normalized['encoding'],
                'body_converted' => $normalized['converted'],
            ]);

            if ($throwOnInvalid) {
                throw new FelException('No se pudo leer la respuesta de Digifact.');
            }

            return null;
        }
    }
}
