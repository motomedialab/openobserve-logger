<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | OpenObserve Instance
    |--------------------------------------------------------------------------
    |
    | The base URL of your OpenObserve instance, plus the organisation and
    | stream that logs are written to. If the URL is empty, the channel
    | still works but discards everything, which suits local development.
    |
    */

    'url' => env('OPENOBSERVE_URL'),
    'organisation' => env('OPENOBSERVE_ORGANISATION', 'default'),
    'stream' => env('OPENOBSERVE_STREAM', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    |
    | The ingest user's credentials, sent as basic auth. If no username is
    | set, no authorisation header is sent.
    |
    */

    'username' => env('OPENOBSERVE_USERNAME'),
    'password' => env('OPENOBSERVE_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Timeouts
    |--------------------------------------------------------------------------
    |
    | How many seconds to wait for OpenObserve to respond, and to connect.
    | Keep these short so a slow ingest never holds up your app. Set them
    | here rather than in the "guzzle" options below.
    |
    */

    'timeout' => (float) env('OPENOBSERVE_TIMEOUT', 2),
    'connect_timeout' => (float) env('OPENOBSERVE_CONNECT_TIMEOUT', 0.5),

    /*
    |--------------------------------------------------------------------------
    | Buffering & Minimum Level
    |--------------------------------------------------------------------------
    |
    | Records are buffered and sent in batches. A batch is sent once the
    | buffer holds this many records, as well as after each response and
    | queue job, and when PHP shuts down. Use 0 for no limit. Records
    | below the minimum level are dropped.
    |
    */

    'buffer_limit' => (int) env('OPENOBSERVE_BUFFER_LIMIT', 50),
    'level' => env('OPENOBSERVE_LEVEL', 'debug'),

    /*
    |--------------------------------------------------------------------------
    | Failure Cooldown
    |--------------------------------------------------------------------------
    |
    | After a failed ingest, sending is paused for this many seconds so an
    | unreachable instance does not slow down every request. Use 0 to turn
    | this off. The pause is shared through a cache store: leave the store
    | empty to use your default store, or use "memory" to keep the pause
    | inside each PHP process.
    |
    */

    'failure_cooldown' => (int) env('OPENOBSERVE_FAILURE_COOLDOWN', 30),
    'cooldown_store' => env('OPENOBSERVE_COOLDOWN_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Compression & Batch Size
    |--------------------------------------------------------------------------
    |
    | Each ingest request is gzipped unless compression is turned off. Any
    | batch bigger than the maximum size, measured as JSON before
    | compression, is split across several requests. Use 0 for no limit.
    |
    */

    'compress' => (bool) env('OPENOBSERVE_COMPRESS', true),
    'max_batch_bytes' => (int) env('OPENOBSERVE_MAX_BATCH_BYTES', 1048576),

    /*
    |--------------------------------------------------------------------------
    | Extra Request Headers
    |--------------------------------------------------------------------------
    |
    | Headers sent with every ingest, such as Cloudflare Access headers.
    | Content-Type, Content-Encoding and the basic auth header are set by
    | the package, so a Content-Type or Content-Encoding here is ignored.
    |
    */

    'headers' => [],

    /*
    |--------------------------------------------------------------------------
    | Guzzle Options
    |--------------------------------------------------------------------------
    |
    | Extra Guzzle request options for each ingest, such as "proxy" or
    | "verify". Set timeouts and headers with the settings above instead.
    |
    */

    'guzzle' => [],

    /*
    |--------------------------------------------------------------------------
    | Extra Fields
    |--------------------------------------------------------------------------
    |
    | Fields added to every record, on top of the app name, environment and
    | hostname.
    |
    */

    'fields' => [],

    /*
    |--------------------------------------------------------------------------
    | Context Key
    |--------------------------------------------------------------------------
    |
    | By default, each record's log context is spread into top-level fields.
    | Set a key to nest the context under that one field instead.
    |
    */

    'context_key' => env('OPENOBSERVE_CONTEXT_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Outbound HTTP Capture
    |--------------------------------------------------------------------------
    |
    | Records outbound HTTP calls made with Laravel's Http client, Guzzle
    | clients that use the package's middleware, and Stripe once
    | captureStripe() has been called. Any setting you leave out of a
    | published config file keeps the package default.
    |
    */

    'http' => [

        /*
        |----------------------------------------------------------------------
        | Turning Capture On
        |----------------------------------------------------------------------
        |
        | Capture is off by default. Recorded calls are written to the
        | channel named here. Turn off the Laravel client capture to record
        | only Guzzle and Stripe calls.
        |
        */

        'enabled' => (bool) env('OPENOBSERVE_HTTP_CAPTURE', false),
        'channel' => env('OPENOBSERVE_HTTP_CAPTURE_CHANNEL', 'openobserve'),
        'capture_laravel_client' => (bool) env('OPENOBSERVE_HTTP_CAPTURE_LARAVEL', true),

        /*
        |----------------------------------------------------------------------
        | Bodies
        |----------------------------------------------------------------------
        |
        | Request and response bodies are stored up to "max_body_bytes".
        | Bodies bigger than "max_payload_bytes" are not read at all. Turn
        | off "record_bodies" to store only each body's size.
        |
        */

        'record_bodies' => (bool) env('OPENOBSERVE_HTTP_RECORD_BODIES', true),
        'max_body_bytes' => (int) env('OPENOBSERVE_HTTP_MAX_BODY_BYTES', 65536),
        'max_payload_bytes' => (int) env('OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES', 1048576),

        /*
        |----------------------------------------------------------------------
        | Choosing Which Calls Are Recorded
        |----------------------------------------------------------------------
        |
        | Leave "only_hosts" empty to record every host. "ignore_hosts" wins
        | over "only_hosts". "ignore_urls" is matched against the host and
        | path, such as "api.example.com/health*". "*" matches anything and
        | matching ignores case.
        |
        */

        'only_hosts' => [],
        'ignore_hosts' => [],
        'ignore_urls' => [],

        /*
        |----------------------------------------------------------------------
        | Client Names
        |----------------------------------------------------------------------
        |
        | Names Laravel Http calls by host, such as
        | '*.algolia.net' => 'algolia'. Only calls that would otherwise be
        | named "laravel-http" are renamed, and the first match wins. A name
        | set with withAttributes() wins over this map.
        |
        */

        'clients' => [],

        /*
        |----------------------------------------------------------------------
        | Redaction
        |----------------------------------------------------------------------
        |
        | Headers, query keys and body keys listed in "redact" are masked on
        | top of the package's defaults. Entries in "redact_except" are never
        | masked, even if they are a default or listed in "redact". Both
        | ignore case. Only use "redact_except" for values that are safe to
        | store.
        |
        */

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
