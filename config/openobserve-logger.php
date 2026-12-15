<?php

declare(strict_types=1);

return [
    'url' => env('OPENOBSERVE_URL'),
    'organisation' => env('OPENOBSERVE_ORGANISATION', 'default'),
    'stream' => env('OPENOBSERVE_STREAM', 'default'),
    'username' => env('OPENOBSERVE_USERNAME'),
    'password' => env('OPENOBSERVE_PASSWORD'),
    'timeout' => 2,
    'connect_timeout' => 0.5,
    'buffer_limit' => 50,
    'level' => 'debug',
    'failure_cooldown' => 30,
    'http' => [
        'enabled' => (bool) env('OPENOBSERVE_HTTP_CAPTURE', false),
        'channel' => env('OPENOBSERVE_HTTP_CAPTURE_CHANNEL', 'openobserve'),
        'max_body_bytes' => (int) env('OPENOBSERVE_HTTP_MAX_BODY_BYTES', 65536),
        'max_payload_bytes' => (int) env('OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES', 1048576),
        'redact' => [
            'headers' => [
                'authorization',
                'proxy-authorization',
                'cookie',
                'set-cookie',
                'api-key',
                'x-api-key',
                'x-algolia-api-key',
                'accesskey',
                'x-goog-api-key',
            ],
            'query' => [
                'api_secret',
                'access_token',
                'key',
                'api_key',
                'apikey',
                'token',
                'client_secret',
                'password',
            ],
            'body' => [
                'password',
                'client_secret',
                'access_token',
                'refresh_token',
                'id_token',
                'api_key',
                'apikey',
                'secret',
                'token',
                'client_assertion',
            ],
        ],
    ],
];
