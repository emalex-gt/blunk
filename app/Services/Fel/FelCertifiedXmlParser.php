<?php

namespace App\Services\Fel;

class FelCertifiedXmlParser
{
    public function parseIdentity(string $xml): array
    {
        $document = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (! $document) {
            return [];
        }

        $dte = $document->xpath('//*[local-name()="DTE"]') ?: [];
        if (count($dte) !== 1) {
            return [];
        }
        $legacy = $dte[0]->xpath('./*[local-name()="DatosDTE"]') ?: [];
        if (count($legacy) > 1 || ($legacy && $dte[0]->xpath('./*[local-name()="Certificacion" or local-name()="DatosEmision"]'))) {
            return [];
        }
        $container = $legacy[0] ?? $dte[0];
        $certification = $container->xpath('./*[local-name()="Certificacion"]') ?: [];
        $issuance = $container->xpath('./*[local-name()="DatosEmision"]') ?: [];
        if (count($certification) !== 1 || count($issuance) !== 1) {
            return [];
        }
        $read = static function ($node, string $name): ?string {
            $child = ($node->xpath('./*[local-name()="'.$name.'"]') ?: [])[0] ?? null;

            return $child === null ? null : trim((string) $child);
        };
        $attribute = static fn ($node, string $name): ?string => isset($node[$name]) ? (string) $node[$name] : null;
        $issuanceFields = [
            $issuance[0]->xpath('./*[local-name()="Emisor"]') ?: [],
            $issuance[0]->xpath('./*[local-name()="Receptor"]') ?: [],
            $issuance[0]->xpath('./*[local-name()="DatosGenerales"]') ?: [],
            $issuance[0]->xpath('./*[local-name()="Totales"]/*[local-name()="GranTotal"]') ?: [],
            $certification[0]->xpath('./*[local-name()="NumeroAutorizacion"]') ?: [],
        ];
        if ($issuanceFields[0] === [] || array_filter($issuanceFields, fn (array $nodes) => count($nodes) > 1)) {
            return [];
        }
        [$issuer, $receiver, $general, $total, $authorization] = array_map(fn (array $nodes) => $nodes[0] ?? null, $issuanceFields);
        $address = ($issuer->xpath('./*[local-name()="DireccionEmisor"]') ?: [])[0] ?? null;
        $phraseNodes = ($issuance[0]->xpath('./*[local-name()="Frases"]') ?: [])[0] ?? null;
        $phrases = $phraseNodes === null ? null : array_map(fn ($phrase) => ['phrase_type' => (string) $phrase['TipoFrase'], 'scenario_code' => (string) $phrase['CodigoEscenario'],
            'resolution_number' => (string) $phrase['NumeroResolucion'], 'resolution_date' => (string) $phrase['FechaResolucion']],
            $issuance[0]->xpath('./*[local-name()="Frases"]/*[local-name()="Frase"]') ?: []);

        return [
            'xml_authorization' => $read($certification[0], 'NumeroAutorizacion'),
            'series' => $authorization === null ? null : $attribute($authorization, 'Serie'),
            'number' => $authorization === null ? null : $attribute($authorization, 'Numero'),
            'certification_date' => $read($certification[0], 'FechaHoraCertificacion'),
            'nit' => $attribute($issuer, 'NITEmisor'), 'issuer_name' => $attribute($issuer, 'NombreEmisor'),
            'trade_name' => $attribute($issuer, 'NombreComercial'), 'code' => $attribute($issuer, 'CodigoEstablecimiento'),
            'address' => $address ? $read($address, 'Direccion') : null, 'postal_code' => $address ? $read($address, 'CodigoPostal') : null,
            'municipality' => $address ? $read($address, 'Municipio') : null, 'department' => $address ? $read($address, 'Departamento') : null,
            'country' => $address ? $read($address, 'Pais') : null, 'phrases' => $phrases,
            'certifier_name' => $read($certification[0], 'NombreCertificador'), 'certifier_nit' => $read($certification[0], 'NITCertificador'),
            'receiver' => $attribute($receiver, 'IDReceptor'), 'document_type' => $attribute($general, 'Tipo'),
            'currency' => $attribute($general, 'CodigoMoneda'),
            'issued_at' => $attribute($general, 'FechaHoraEmision'),
            'total' => $total === null ? null : trim((string) $total),
        ];
    }

    /**
     * @return array{uuid?: string, series?: string, number?: string, certification_date?: string}
     */
    public function parse(string $xml): array
    {
        $result = [];

        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $document) {
            return $result;
        }

        $authorizationNodes = $document->xpath('//*[local-name()="NumeroAutorizacion"]') ?: [];

        if ($authorizationNodes !== []) {
            $node = $authorizationNodes[0];
            $attributes = $node->attributes();
            $result['uuid'] = trim((string) $node) ?: null;
            $result['series'] = filled((string) ($attributes['Serie'] ?? '')) ? (string) $attributes['Serie'] : null;
            $result['number'] = filled((string) ($attributes['Numero'] ?? '')) ? (string) $attributes['Numero'] : null;
        }

        $dateNodes = $document->xpath('//*[local-name()="FechaHoraCertificacion"]') ?: [];

        if ($dateNodes !== []) {
            $result['certification_date'] = trim((string) $dateNodes[0]) ?: null;
        }

        return array_filter($result, fn ($value) => filled($value));
    }
}
