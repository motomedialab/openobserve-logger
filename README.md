# MotoMediaLab OpenObserve Logger

[![MIT License](https://img.shields.io/badge/License-MIT-green.svg)](https://choosealicense.com/licenses/mit/)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/motomedialab/openobserve-logger.svg?style=flat-square)](https://packagist.org/packages/motomedialab/openobserve-logger)
[![Total Downloads](https://img.shields.io/packagist/dt/motomedialab/openobserve-logger.svg?style=flat-square)](https://packagist.org/packages/motomedialab/openobserve-logger)
[![Tests](https://github.com/motomedialab/openobserve-logger/actions/workflows/tests.yml/badge.svg)](https://github.com/motomedialab/openobserve-logger/actions/workflows/tests.yml)

A buffered Laravel log driver for [OpenObserve](https://openobserve.ai), with optional recording of outbound HTTP calls.

## What it does

- Adds an `openobserve` log driver and a ready-made `openobserve` channel.
- Buffers log records and sends them to OpenObserve in batches, so a request makes one ingest call, not one per line.
- Never throws. If OpenObserve is down or slow, the failure goes to PHP's `error_log` and your app carries on.
- Can record every outbound API call (Laravel's HTTP client, Guzzle-based SDKs and Stripe) as structured, redacted log records. This is off by default.

## Installation

You can install the package via composer:

```bash
composer require motomedialab/openobserve-logger
```

The service provider is registered automatically. To publish the config file:

```bash
php artisan vendor:publish --tag=openobserve-logger-config
```

Requires PHP 8.2+ and Laravel 11, 12 or 13. The Stripe SDK (`stripe/stripe-php`) is suggested, not required. It is only needed if you want to record Stripe calls.

## Configuration

Set these in your `.env` file:

| Variable                           | Default       | Description                                                  |
|------------------------------------|---------------|--------------------------------------------------------------|
| `OPENOBSERVE_URL`                  | none          | Base URL of your OpenObserve instance. Empty disables ingest. |
| `OPENOBSERVE_ORGANISATION`         | `default`     | The OpenObserve organisation.                                |
| `OPENOBSERVE_STREAM`               | `default`     | The stream to write to.                                      |
| `OPENOBSERVE_USERNAME`             | none          | Ingest user (basic auth).                                    |
| `OPENOBSERVE_PASSWORD`             | none          | Ingest user password.                                        |
| `OPENOBSERVE_HTTP_CAPTURE`         | `false`       | Record outbound HTTP calls.                                  |
| `OPENOBSERVE_HTTP_CAPTURE_CHANNEL` | `openobserve` | The log channel that recorded calls are written to.          |
| `OPENOBSERVE_HTTP_MAX_BODY_BYTES`  | `65536`       | Maximum body size stored per request or response.            |

The published config file also holds `timeout` (2 seconds), `connect_timeout` (1 second), `buffer_limit` (50 records), `http.max_parse_bytes` and the `http.redact` lists.

If `OPENOBSERVE_URL` is empty, the channel is created but discards everything.

## Logging to OpenObserve

### The default channel

The package adds a channel called `openobserve` to your logging config. It only does this if your app has not already defined a channel with that name. If you define your own, yours is kept.

Use it directly:

```php
use Illuminate\Support\Facades\Log;

Log::channel('openobserve')->warning('Payment retry scheduled', ['order_id' => 123]);
```

Context keys become top-level fields in OpenObserve. Each record also has `_timestamp`, `level`, `message` and `extra`.

To send your normal application logs there, add it to your stack in `.env`:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=daily,openobserve
```

### Extra channels per stream

Define more channels with the same driver to write to other streams. Any of `url`, `organisation`, `stream`, `username`, `password` and `buffer_limit` can be overridden. Anything you leave out falls back to the package config.

```php
// config/logging.php
'channels' => [
    'audit' => [
        'driver' => 'openobserve',
        'stream' => 'audit',
    ],
],
```

### Buffering

Records are held in memory and sent as one batch. A buffer is flushed:

- when it reaches `buffer_limit` records (50 by default);
- after the HTTP response has been sent (the `terminating` callback);
- after each queue job, whether it succeeds, throws or fails;
- when PHP shuts down.

This means a queue worker logging to `openobserve` inside a job sees those records in OpenObserve once the job ends, not when the worker exits.

Failures never throw. A failed ingest is written to `error_log` and the records are dropped.

## Recording outbound HTTP calls

Turn it on with:

```dotenv
OPENOBSERVE_HTTP_CAPTURE=true
```

When it is off, no listeners are registered and the Guzzle middleware passes requests straight through.

### Laravel HTTP client

Once enabled, every call made with the `Http` facade is recorded. There is nothing else to set up. These are recorded with the client name `laravel-http`.

### Guzzle-based SDKs

SDKs that build their own Guzzle client need the middleware. Give it a name so you can filter on it later:

```php
use GuzzleHttp\Client;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

$client = new Client([
    'handler' => OpenObserveLogger::guzzleHandlerStack('algolia'),
]);
```

If you already build a handler stack, push the middleware onto it instead:

```php
$stack->push(OpenObserveLogger::guzzleMiddleware('algolia'), 'openobserve-logger');
```

### Stripe

The Stripe SDK uses its own HTTP client. Call `captureStripe()` after you have configured Stripe, for example in a service provider's `boot()` method:

```php
use Stripe\Stripe;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

Stripe::setApiKey(config('services.stripe.secret'));

OpenObserveLogger::captureStripe();
```

It wraps whichever HTTP client Stripe is currently using, so call it after any custom client is set. It does nothing if capture is disabled or the Stripe SDK is not installed. Calling it twice is safe. Stripe calls are recorded with the client name `stripe`.

### What is recorded

Each call becomes one log record. The message looks like `POST api.example.com/v1/charges 200`, or `failed` if there was no response.

| Field                | Description                                                       |
|----------------------|-------------------------------------------------------------------|
| `client`             | `laravel-http`, `stripe`, or the name you gave the middleware.    |
| `app`                | `app.name`.                                                       |
| `environment`        | `app.env`.                                                        |
| `hostname`           | The server's hostname.                                            |
| `outcome`            | `success`, `http_error` (status 400 or above) or `connection_failed`. |
| `trace_id`           | A UUID shared by every call in the same request, job or command.  |
| `origin`             | `type` (`http`, `job` or `console`) and `name` (route name, job class or command). |
| `user_id`            | The authenticated user's ID, if any.                              |
| `duration_ms`        | How long the call took.                                           |
| `request`            | `method`, `url`, `host`, `path`, `headers`, `body` and `body_bytes`. |
| `response`           | `status`, `headers`, `body` and `body_bytes`. Null if there was no response. |
| `error`              | The exception message for failed connections.                     |

The log level is `info` for success, `warning` for 4xx and `error` for 5xx or a failed connection.

### Redaction

Sensitive values are replaced with `[REDACTED]` before anything is stored.

- Headers are matched by name, case-insensitively.
- Query string values are matched by key, in the logged URL.
- JSON bodies are matched by key at any depth. Form bodies are matched by key, including nested keys such as `user[password]`.
- Other body types are stored as they are, so avoid capturing endpoints that return secrets in plain text.

The defaults are:

| List      | Keys                                                                                                                                               |
|-----------|----------------------------------------------------------------------------------------------------------------------------------------------------|
| `headers` | `authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `api-key`, `x-api-key`, `x-algolia-api-key`, `accesskey`, `x-goog-api-key`        |
| `query`   | `api_secret`, `access_token`, `key`, `api_key`, `apikey`, `token`, `client_secret`, `password`                                                     |
| `body`    | `password`, `client_secret`, `access_token`, `refresh_token`, `id_token`, `api_key`, `apikey`, `secret`, `token`, `client_assertion`               |

To change them, publish the config and edit `http.redact`. Your list replaces the default for that key, so copy the defaults you still want. Entries are matched case-insensitively. A list you leave out keeps the package default.

```php
// config/openobserve-logger.php
'redact' => [
    'headers' => ['authorization', 'cookie', 'x-internal-secret'],
],
```

### Body limits and placeholders

- Bodies are redacted first, then cut to `http.max_body_bytes` (64 KB by default). A cut body ends with `…[truncated]`.
- Bodies larger than `http.max_parse_bytes` (2 MB by default) are not read at all. The body is `[body too large to capture]`.
- Binary content types, such as images or PDFs, are stored as `[binary image/png]`.
- Streams that cannot be rewound are stored as `[stream not captured]`, so the recorder never consumes a body your code still needs.

`body_bytes` always holds the real size, when it is known.

## OpenObserve setup

The package only needs somewhere to send logs. In OpenObserve:

1. Create a stream for your app, for example `my-app`. Set `OPENOBSERVE_STREAM` to its name.
2. Create an ingest-only user (a service account) with write access to that stream and nothing else. Use its credentials for `OPENOBSERVE_USERNAME` and `OPENOBSERVE_PASSWORD`.
3. Set retention and who can read the stream in OpenObserve. The package does not manage either.
4. Allow outbound traffic from your app's network to the OpenObserve host, for example through a firewall or egress rule.

## Testing

Run the test suite with:

```bash
composer install
vendor/bin/pest
```

In your own tests, point the channel at nothing by leaving `OPENOBSERVE_URL` empty, or fake the HTTP client as normal. Capture is off by default, so it will not affect your tests.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
