<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| The client's existing inventory system
|--------------------------------------------------------------------------
|
| The module reads reference data from the existing system's API and posts
| each stock transaction to it. The API is specified in
| docs/client-system/Endpoint_to_Source_Traceability.xlsx; how this module
| uses it is in docs/existing-system-integration.md.
|
*/

return [
    // "fake": sample data shaped like their API (development and tests). "http": the real API.
    'driver' => env('EXISTING_SYSTEM_DRIVER', 'fake'),

    // When false, the scheduler neither copies their data nor sends postings.
    'enabled' => (bool) env('EXISTING_SYSTEM_ENABLED', false),

    'base_url' => rtrim((string) env('EXISTING_SYSTEM_BASE_URL', ''), '/'),

    // Assumed: OAuth 2 client credentials (their endpoints use scopes). Not yet confirmed by their developer.
    // If EXISTING_SYSTEM_TOKEN is set, it is sent as-is instead.
    'auth' => [
        'token_url' => env('EXISTING_SYSTEM_TOKEN_URL'),
        'client_id' => env('EXISTING_SYSTEM_CLIENT_ID'),
        'client_secret' => env('EXISTING_SYSTEM_CLIENT_SECRET'),
        'static_token' => env('EXISTING_SYSTEM_TOKEN'),
        'scopes' => [
            'catalog:read', 'branches:read', 'suppliers:read', 'users:read', 'roles:read', 'statuses:read',
            'purchasing:read', 'requisitions:read', 'transfers:read', 'stock:read', 'services:read',
            'receipts:write', 'transfers:write', 'usage:write', 'purchases:write', 'suppliers:write',
            'adjustments:write', 'integration:read',
        ],
    ],

    'timeout' => 20,

    // Records per page when reading (their maximum is 200).
    'page_size' => 200,

    // How often a posting is retried after a network error, 429 or 5xx before it is marked failed.
    'max_attempts' => 10,

    // A finished item with more than this share of its fill left (after services were recorded on it)
    // is checked with the person finishing it. Their system holds such disposals for review at its own
    // tolerance (not yet given); keep the two in step.
    'residual_tolerance_percent' => (float) env('EXISTING_SYSTEM_RESIDUAL_TOLERANCE', 15),

    // Their role names mapped to this module's roles (admin, branch-admin, worker).
    // To be filled in from their role list; unmapped roles get no access in the module.
    'roles' => [
        // 'Super Admin' => 'admin',
        // 'Branch Manager' => 'branch-admin',
        // 'Stylist' => 'worker',
    ],
];
