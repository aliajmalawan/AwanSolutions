<?php
// Per-number credentials (phone_number_id, WABA id, access token) live in the `channels`
// table (token encrypted). Only app-wide Meta settings are read from the environment.
return [
    // Test hook (tests/acceptance.php): with APP_ENV=testing and GRAPH_API_BASE set, the client talks to a local test double of Meta's API.
    // Never active in production (APP_ENV is not 'testing'); bin/preflight.php warns if it is.
    'graph_url'    => (env('APP_ENV') === 'testing' && env('GRAPH_API_BASE')) ? rtrim((string)env('GRAPH_API_BASE'), '/') : 'https://graph.facebook.com/' . env('META_GRAPH_API_VERSION', 'v21.0'),
    'verify_token' => env('WEBHOOK_VERIFY_TOKEN', ''),
    // optional: lets the webhook check confirm it is OUR app that is subscribed. Set on Integrations → WhatsApp (settings table) or META_APP_ID in .env.
    'app_id'       => (class_exists(\App\Models\Setting::class) ? \App\Models\Setting::get('meta_app_id') : '') ?: (string)env('META_APP_ID', ''),
    'app_secret'   => env('META_APP_SECRET', ''),
    // Per-kind size limits in MB (WhatsApp Cloud API maximums). Lower them here if you want stricter limits.
    'media_limits_mb' => ['image' => 5, 'sticker' => 1, 'audio' => 16, 'video' => 16, 'document' => 100],
    // cURL behaviour (seconds) and how many times a temporary failure is attempted in total
    'connect_timeout' => 10,
    'timeout'        => 30,
    'upload_timeout'  => 120,
    'max_attempts'    => 3,
    'allow_http'      => env('APP_ENV') === 'testing' && (bool)env('GRAPH_API_BASE'), // tests only: lets the client talk to the local test double
];
