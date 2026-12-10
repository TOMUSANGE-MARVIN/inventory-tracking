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

    /*
    | Postings that move stock their system may still move itself (Statuses
    | workbook, Gaps register). Turned off, the module still records and
    | tracks everything, but marks the posting "not sent" instead of sending
    | it, so the stock is not moved twice. Turn each on once their side stops:
    |  - head_office_dispatches: approving a requisition issues Head Office
    |    stock straight away (GAP-05/06). Off holds every dispatch from Head
    |    Office, with its receipt, cancellation and missing-item decisions.
    |  - service_usage: completing a service deducts its grams (bk_status 3).
    |    Off holds usage events and their reversals.
    |  - emergency_purchases: approving an inventory expense request adds
    |    branch stock (exp_cat 3).
    | A posting held while off stays unsent when the switch is turned on.
    */
    'post' => [
        'head_office_dispatches' => (bool) env('EXISTING_SYSTEM_POST_HEAD_OFFICE_DISPATCHES', true),
        'service_usage' => (bool) env('EXISTING_SYSTEM_POST_SERVICE_USAGE', true),
        'emergency_purchases' => (bool) env('EXISTING_SYSTEM_POST_EMERGENCY_PURCHASES', true),
    ],

    'sync' => [
        // Read every 5 minutes, and only the last recent_days of documents (filtered by date on their side).
        // Everything else is read hourly, and everything in full nightly at full_at.
        'frequent' => ['purchase-orders', 'requisitions', 'transfers', 'stock-levels'],
        'recent_days' => (int) env('EXISTING_SYSTEM_RECENT_DAYS', 60),
        'full_at' => env('EXISTING_SYSTEM_FULL_SYNC_AT', '02:30'),
        // The date filter each document list takes (their workbook's filter names).
        'date_filters' => [
            'purchase-orders' => 'order_date_from',
            'requisitions' => 'date_from',
            'transfers' => 'date_from',
        ],
    ],

    // Their requisitions and transfer orders a dispatch can be tied to, by status. APPROVED_FOR_DISPATCH is
    // their target once GAP-06 is adopted; ISSUED / PARTIALLY_ISSUED are today's (stock already issued).
    'dispatchable' => [
        'requisition' => ['APPROVED_FOR_DISPATCH', 'PARTIALLY_ISSUED', 'ISSUED'],
        'transfer' => ['DISPATCH_PENDING', 'DISPATCHED'],
    ],

    // Their role names mapped to this module's roles (admin, branch-admin, worker).
    // To be filled in from their role list; unmapped roles get no access in the module.
    'roles' => [
        // 'Super Admin' => 'admin',
        // 'Branch Manager' => 'branch-admin',
        // 'Stylist' => 'worker',
    ],
];
