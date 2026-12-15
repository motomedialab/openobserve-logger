<?php

declare(strict_types=1);

return [
    'url' => env('OPENOBSERVE_URL'),
    'organisation' => env('OPENOBSERVE_ORGANISATION', 'default'),
    'stream' => env('OPENOBSERVE_STREAM', 'default'),
    'username' => env('OPENOBSERVE_USERNAME'),
    'password' => env('OPENOBSERVE_PASSWORD'),
    'timeout' => (float) env('OPENOBSERVE_TIMEOUT', 2),
    'connect_timeout' => (float) env('OPENOBSERVE_CONNECT_TIMEOUT', 0.5),
    'buffer_limit' => (int) env('OPENOBSERVE_BUFFER_LIMIT', 50),
    'level' => env('OPENOBSERVE_LEVEL', 'debug'),
    'failure_cooldown' => (int) env('OPENOBSERVE_FAILURE_COOLDOWN', 30),
    'cooldown_store' => env('OPENOBSERVE_COOLDOWN_STORE'),
    'compress' => (bool) env('OPENOBSERVE_COMPRESS', true),
    'max_batch_bytes' => (int) env('OPENOBSERVE_MAX_BATCH_BYTES', 1048576),
    'headers' => [],
    'guzzle' => [],
    'fields' => [],
    'context_key' => env('OPENOBSERVE_CONTEXT_KEY'),
    'http' => [
        'enabled' => (bool) env('OPENOBSERVE_HTTP_CAPTURE', false),
        'channel' => env('OPENOBSERVE_HTTP_CAPTURE_CHANNEL', 'openobserve'),
        'max_body_bytes' => (int) env('OPENOBSERVE_HTTP_MAX_BODY_BYTES', 65536),
        'max_payload_bytes' => (int) env('OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES', 1048576),
        'capture_laravel_client' => (bool) env('OPENOBSERVE_HTTP_CAPTURE_LARAVEL', true),
        'record_bodies' => (bool) env('OPENOBSERVE_HTTP_RECORD_BODIES', true),
        'only_hosts' => [],
        'ignore_hosts' => [],
        'ignore_urls' => [],
        'clients' => [],
        'redact' => [
            'headers' => [],
            'query' => [],
            'body' => [],
        ],
        'redact_except' => [
            'headers' => [],
            'query' => [],
            'body' => [],
        ],
    ],
];
