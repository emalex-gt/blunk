<?php

namespace App\Services\Fel;

use App\Services\Fel\Providers\Digifact\DigifactCancellationResponse;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

final class FelCancellationDiagnostics
{
    public static function result(?array $response, ?Throwable $error, array $transport): array
    {
        $response = $error instanceof FelException ? $error->responsePayload() : $response;
        $message = $error?->getMessage();
        $kind = match (true) {
            $error === null => 'confirmed',
            DigifactCancellationResponse::hasTechnicalCancellationSignal($response ?? []) => 'already_cancelled_notice',
            $error instanceof ConnectionException => preg_match('/timeout|timed out|cURL error 28/i', $message ?? '') ? 'timeout' : 'connection',
            $error instanceof FelProviderRejectedException => 'rejection',
            ($transport['invalid_response'] ?? false) => 'invalid_response',
            default => 'ambiguous',
        };

        return [
            'kind' => $kind,
            'http_status' => $transport['http_status'] ?? null,
            'transport_posts' => $transport['posts'] ?? [],
            'provider_code' => self::sanitize($response['Codigo'] ?? $response['codigo'] ?? null),
            'provider_message' => self::sanitize($response['Mensaje'] ?? $response['mensaje'] ?? $response['Descripcion'] ?? null),
            'already_cancelled_report' => self::sanitize(DigifactCancellationResponse::alreadyCancelledReport($response ?? [])),
            'exception_class' => $error ? $error::class : null,
            'exception_message' => self::sanitize($message),
            'response' => self::sanitize($response),
        ];
    }

    public static function sanitize(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $entry) {
                if (preg_match('/token|password|contrase|secret|authorization|cookie|credential|api[_-]?key/i', (string) $key)) {
                    unset($value[$key]);
                } else {
                    $value[$key] = self::sanitize($entry);
                }
            }

            return $value;
        }

        if (! is_string($value)) {
            return $value;
        }

        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace('/\b(?:Bearer\s+|eyJ)[A-Za-z0-9._~+\/=\-]+/i', '[redactado]', $value);

        return preg_replace('/\b(token|password|secret|authorization|api[_-]?key|credential)\s*["\x27]?\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;}]+)/i', '$1=[redactado]', $value);
    }
}
