<?php

declare(strict_types=1);

return [

    // Base URL of the Convertroo installation.
    'url' => env('CONVERTROO_URL', 'https://convertroo.com'),

    // Workspace API key with the `contacts:write` scope
    // (Convertroo → API tokens). Keep it server-side only.
    'key' => env('CONVERTROO_API_KEY'),

    // Mark contacts as confirmed by default. Use true only when your app has
    // verified the address AND holds permission to subscribe it.
    'confirmed' => (bool) env('CONVERTROO_CONFIRMED', false),

    'timeout' => (int) env('CONVERTROO_TIMEOUT', 30),

    // Attempts for connection errors, HTTP 429 and HTTP 5xx.
    'retries' => (int) env('CONVERTROO_RETRIES', 3),
    // The delay doubles on each attempt and follows the server's Retry-After
    // when that is longer, up to the maximum.
    'retry_delay_ms' => (int) env('CONVERTROO_RETRY_DELAY_MS', 500),
    'retry_max_delay_ms' => (int) env('CONVERTROO_RETRY_MAX_DELAY_MS', 5000),

    // Remember what was sent for each email (in a local table) and skip
    // contacts that have not changed since. Requires `php artisan migrate`.
    // The table holds a hash of each email, not the address, and is tied to
    // the URL and API key above: changing either sends every contact again.
    'track' => [
        'enabled' => (bool) env('CONVERTROO_TRACK', true),
        'connection' => env('CONVERTROO_TRACK_CONNECTION'),
        'table' => 'convertroo_contacts',

        // Send an unchanged contact again once its last sync is older than
        // this many days (repairs contacts deleted in Convertroo). 0 = never.
        'resend_after_days' => (int) env('CONVERTROO_RESEND_AFTER_DAYS', 0),
    ],

    // Log rejected contacts (warning), failed requests (error), sent batches
    // (info) and skipped ones (debug). Null channel = the app's default.
    // Rejected contacts are logged with their email address.
    'log' => [
        'enabled' => (bool) env('CONVERTROO_LOG', true),
        'channel' => env('CONVERTROO_LOG_CHANNEL'),
    ],

    // Connection/queue used by Convertroo::queue(). Null uses the app defaults.
    'queue' => [
        'connection' => env('CONVERTROO_QUEUE_CONNECTION'),
        'name' => env('CONVERTROO_QUEUE'),
    ],
];
