<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Stock tracking: module-only settings
|--------------------------------------------------------------------------
*/

return [
    'low_stock' => [
        // Who is emailed besides the location's own email address and the
        // admins (and that branch's admins) who have a real email address.
        // Comma-separated, e.g. "lisa@example.com,stores@example.com".
        'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOW_STOCK_EMAILS', ''))))),

        // When the daily summary of everything still low goes out (24 h clock, the app's timezone).
        'summary_at' => env('LOW_STOCK_SUMMARY_AT', '07:00'),
    ],
];
