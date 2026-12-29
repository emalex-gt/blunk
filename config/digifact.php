<?php

return [
    'env' => env('DIGIFACT_ENV', 'test'),
    'base_url' => env('DIGIFACT_ENV', 'test') === 'production'
        ? env('DIGIFACT_PROD_BASE_URL')
        : env('DIGIFACT_TEST_BASE_URL'),
    'test_base_url' => env('DIGIFACT_TEST_BASE_URL', 'https://testnucgt.digifact.com/api'),
    'production_base_url' => env('DIGIFACT_PROD_BASE_URL', 'https://nucgt.digifact.com/gt.com.apinuc/api'),
    'username' => env('DIGIFACT_USERNAME'),
    'password' => env('DIGIFACT_PASSWORD'),
    'token' => env('DIGIFACT_TOKEN'),
    'timeout' => (int) env('DIGIFACT_TIMEOUT', 10),
    'connect_timeout' => (int) env('DIGIFACT_CONNECT_TIMEOUT', 5),
    'token_timeout' => (int) env('DIGIFACT_TOKEN_TIMEOUT', 10),
    'certification_timeout' => (int) env('DIGIFACT_CERTIFICATION_TIMEOUT', 20),
    // Shared checkout budget, including local preparation, token and certification.
    'pos_certification_budget_ms' => 7000,
    // Local QA only. DigifactInvoiceService additionally hard-blocks this
    // switch outside local/testing, even if it is accidentally configured.
    'simulate_certification_timeout' => env('FEL_SIMULATE_CERTIFICATION_TIMEOUT', false),
    'document_timeout' => (int) env('DIGIFACT_DOCUMENT_TIMEOUT', 15),
    'lookup_timeout' => (int) env('DIGIFACT_LOOKUP_TIMEOUT', 10),
    'endpoints' => [
        'token' => env('DIGIFACT_TOKEN_PATH', 'login/get_token'),
        'shared' => env('DIGIFACT_SHARED_PATH', 'Shared'),
        'certify_invoice' => env('DIGIFACT_CERTIFY_INVOICE_PATH', 'v2/transform/nuc_json'),
        'cancel_invoice' => env('DIGIFACT_CANCEL_INVOICE_PATH', 'CancelFelGT'),
        'get_document' => env('DIGIFACT_GET_DOCUMENT_PATH', 'GetDocument'),
    ],
    // Keep live FEL cancellations disabled until the CancelFelGT contract has
    // been validated against the configured TEST tenant.
    'cancel_invoice_enabled' => env('DIGIFACT_CANCEL_INVOICE_ENABLED', false),
    'cancel_invoice_require_second_admin' => env('DIGIFACT_CANCEL_INVOICE_REQUIRE_SECOND_ADMIN', false),
];
