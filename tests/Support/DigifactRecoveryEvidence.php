<?php

namespace Tests\Support;

final class DigifactRecoveryEvidence
{
    public const UUID = '00000000-0000-4000-8000-000000000075';

    public static function payload(string $total = '100.00', string $issuedAt = '2026-10-30T15:33:25-06:00'): array
    {
        return [
            'Seller' => ['TaxID' => '5888492'],
            'Buyer' => ['TaxID' => 'CF'],
            'Header' => ['DocType' => 'FACT', 'Currency' => 'GTQ', 'IssuedDateTime' => $issuedAt],
            'Totals' => ['GrandTotal' => ['InvoiceTotal' => $total]],
        ];
    }

    public static function candidate(array $payload, string $reference, array $raw, ?string $xml = null): array
    {
        return [
            'found' => true,
            'outcome' => 'document_candidate',
            'authNumber' => $raw['GUID'] ?? $raw['UUID'] ?? $raw['Autorizacion'],
            'reference' => $reference,
            'status' => 'VIGENTE',
            'issuerTaxID' => data_get($payload, 'Seller.TaxID'),
            'receiverTaxID' => data_get($payload, 'Buyer.TaxID'),
            'documentType' => data_get($payload, 'Header.DocType'),
            'currency' => data_get($payload, 'Header.Currency'),
            'issuedTimeStamp' => data_get($payload, 'Header.IssuedDateTime'),
            'totalAmount' => (string) data_get($payload, 'Totals.GrandTotal.InvoiceTotal'),
            'xml' => $xml,
            'raw' => $raw,
        ];
    }
}
