<?php

namespace App\Services\Fel\Providers\Digifact;

use Illuminate\Support\Str;

final class DigifactCancellationResponse
{
    private const MESSAGE_FIELDS = ['Mensaje', 'mensaje', 'Descripcion', 'descripcion', 'message', 'Error', 'error'];

    private const ALREADY_CANCELLED_PREFIX = '^\s*El\h+Documento\h+ya\h+se\h+ha\h+marcado\h+como\h+Anulado\b';

    private const TECHNICAL_MARKER = '^\h*Error en Anulaci[oó]n, seg[uú]n especificaciones de la LEY DEL IVA, para aplicar ANULACIONES:\h*DocumentoYaCancelado\b';

    public static function hasTechnicalCancellationSignal(array $response): bool
    {
        $data = $response['ResponseDATA1'] ?? null;

        return is_string($data) && (preg_match('~'.self::TECHNICAL_MARKER.'~imu', $data)
            || preg_match('~^\s*DocumentoYaCancelado\s*$~iuD', $data));
    }

    public static function isRejectionHttpStatus(int $status): bool
    {
        return ($status >= 200 && $status < 300) || in_array($status, [400, 422], true);
    }

    public static function hasAlreadyCancelledSignal(array $response): bool
    {
        if (self::hasTechnicalCancellationSignal($response)) {
            return true;
        }
        foreach (self::MESSAGE_FIELDS as $field) {
            $message = $response[$field] ?? null;
            if (is_string($message) && preg_match('~'.self::ALREADY_CANCELLED_PREFIX.'~iu', $message)) {
                return true;
            }
        }

        return false;
    }

    public static function alreadyCancelledReport(array $response): ?array
    {
        if (self::hasTechnicalCancellationSignal($response)) {
            $data = $response['ResponseDATA1'];
            $date = $response['ResponseDATA2'] ?? null;
            $timestamp = null;
            if (is_string($date) && preg_match('~\AFecha de marca de cancelado=([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})\z~', $date, $matches)) {
                $parsed = date_parse_from_format('!Y-m-d\TH:i:s', $matches[1]);
                if ($parsed['warning_count'] === 0 && $parsed['error_count'] === 0 && $parsed['year'] > 0) {
                    $timestamp = $matches[1];
                }
            }

            return [
                'field' => 'ResponseDATA1', 'message' => $data, 'fcid' => null,
                'reported_cancelled_at' => $timestamp,
                'complete_marker' => self::code($response) === '9019' && preg_match('~'.self::TECHNICAL_MARKER.'\h*\r?$~imu', $data) === 1,
            ];
        }

        foreach (self::MESSAGE_FIELDS as $field) {
            $message = $response[$field] ?? null;
            if (is_string($message) && preg_match(
                '~'.self::ALREADY_CANCELLED_PREFIX.'(?:\h+FCID\h*\[([^\[\]\r\n]+)\])?\h*,\h*ANULADO\h*,\h*Fecha\h+emisi[oó]n\b~iu',
                $message,
                $matches,
            )) {
                return ['field' => $field, 'message' => $message, 'fcid' => isset($matches[1]) ? trim($matches[1]) : null];
            }
        }

        return null;
    }

    public static function code(array $response): ?string
    {
        $codes = [];
        foreach (['Codigo', 'codigo'] as $field) {
            if (! array_key_exists($field, $response)) {
                continue;
            }
            if (! is_int($response[$field]) && ! is_string($response[$field])) {
                return null;
            }
            $codes[] = (string) $response[$field];
        }

        return $codes !== [] && count(array_unique($codes)) === 1 && ctype_digit($codes[0]) ? $codes[0] : null;
    }

    public static function confirms(array $response, string $uuid): bool
    {
        if (self::hasTechnicalCancellationSignal($response)) {
            return false;
        }
        $code = self::code($response);
        if ($code !== '1' && ($code !== '9019' || ! Str::isUuid($uuid) || ! self::alreadyCancelledReport($response))) {
            return false;
        }
        $matched = false;
        foreach (['Autorizacion', 'autorizacion'] as $field) {
            if (! array_key_exists($field, $response)) {
                continue;
            }
            $authorization = $response[$field];
            if (! is_string($authorization) || ! hash_equals(strtoupper($uuid), strtoupper(trim($authorization)))) {
                return false;
            }
            $matched = true;
        }

        return $uuid !== '' && $matched;
    }
}
