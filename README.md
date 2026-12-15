# MotoMediaLab OpenObserve Logger

[![MIT License](https://img.shields.io/badge/License-MIT-green.svg)](https://choosealicense.com/licenses/mit/)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/motomedialab/openobserve-logger.svg?style=flat-square)](https://packagist.org/packages/motomedialab/openobserve-logger)
[![Total Downloads](https://img.shields.io/packagist/dt/motomedialab/openobserve-logger.svg?style=flat-square)](https://packagist.org/packages/motomedialab/openobserve-logger)
[![Tests](https://github.com/motomedialab/openobserve-logger/actions/workflows/tests.yml/badge.svg)](https://github.com/motomedialab/openobserve-logger/actions/workflows/tests.yml)

A buffered Laravel log driver for [OpenObserve](https://openobserve.ai), with optional recording of outbound HTTP calls.

## What it does

- Adds an `openobserve` log driver and a ready-made `openobserve` channel.
- Buffers log records and sends them to OpenObserve in batches, so a request makes one ingest call, not one per line.
- Never throws. If OpenObserve is down or slow, the failure goes to Laravel's emergency log (`logging.channels.emergency.path`, which is `storage/logs/laravel.log` unless you set it) and your app carries on.
- Can record every outbound API call made through Laravel's HTTP client or a Guzzle-based SDK as structured, redacted log records. This is off by default.

## Installation

You can install the package via composer:

```bash
composer require motomedialab/openobserve-logger
```

The service provider is registered automatically. To publish the config file:

```bash
php artisan vendor:publish --tag=openobserve-logger-config
```

Requires PHP 8.3+ and Laravel 12 or 13.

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
| `OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES` | `1048576`   | Bodies larger than this are not read or redacted, and are logged as `[Payload too large]`. |

The published config file also holds:

| Key                | Default | Description                                                                 |
|--------------------|---------|-----------------------------------------------------------------------------|
| `timeout`          | `2`     | Seconds to wait for OpenObserve to respond.                                 |
| `connect_timeout`  | `0.5`   | Seconds to wait for a connection to OpenObserve.                            |
| `buffer_limit`     | `50`    | Records held before a batch is sent.                                        |
| `level`            | `debug` | The minimum level sent. Records below it are dropped.                       |
| `failure_cooldown` | `30`    | Seconds to stop sending after a failed ingest. `0` turns the pause off.     |

It also holds the `http.redact` lists.

If `OPENOBSERVE_URL` is empty, the channel is created but discards everything.

## Logging to OpenObserve

### The default channel

The package adds a channel called `openobserve` to your logging config. It only does this if your app has not already defined a channel with that name. If you define your own, yours is kept.

Use it directly:

```php
use Illuminate\Support\Facades\Log;

Log::channel('openobserve')->warning('Payment retry scheduled', ['order_id' => 123]);
```

Context keys become top-level fields in OpenObserve. Each record also has `_timestamp`, `level`, `message` and `extra`. These four always hold the record's own values, so a context key with the same name is ignored.

Context values are normalised the way Monolog's own formatters do it. An exception becomes its `class`, `message`, `code`, `file` and `trace`, dates become strings and resources become a short description. If one record still cannot be encoded, it is skipped and noted in Laravel's emergency log (`logging.channels.emergency.path`, which is `storage/logs/laravel.log` unless you set it), and the rest of the batch is sent.

To send your normal application logs there, add it to your stack in `.env`:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=daily,openobserve
```

### Extra channels per stream

Define more channels with the same driver to write to other streams. Any of `url`, `organisation`, `stream`, `username`, `password`, `buffer_limit`, `level` and `failure_cooldown` can be overridden. Anything you leave out falls back to the package config.

```php
// config/logging.php
'channels' => [
    'audit' => [
        'driver' => 'openobserve',
        'stream' => 'audit',
        'level' => 'warning',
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

Other long-running processes, such as `schedule:work` or your own daemons, are not flushed between tasks. Their records are sent when the buffer reaches `buffer_limit` or when the process shuts down. To send them sooner, flush the buffers yourself:

```php
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;

app(BufferRegistry::class)->flush();
```

### When OpenObserve is unreachable

Failures never throw. A failed ingest, whether a connection error or a non-2xx response, is written to Laravel's emergency log (`logging.channels.emergency.path`, which is `storage/logs/laravel.log` unless you set it) and the records are dropped. A failed buffer flush is reported there too.

On Kubernetes or Docker you may want `'emergency' => ['path' => 'php://stderr']` in `config/logging.php` so these messages show in your container logs.

After a failure the channel stops sending for `failure_cooldown` seconds (30 by default) within that PHP process. Batches flushed in that window are dropped without a request, so a slow or down OpenObserve does not add a timeout to every request or job. The failure is reported once per window, not once per batch. The short `connect_timeout` keeps the first failed attempt cheap.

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

### What is recorded

Each call becomes one log record. The message looks like `POST api.example.com/v1/orders 200`, or `failed` if there was no response.

| Field                | Description                                                       |
|----------------------|-------------------------------------------------------------------|
| `client`             | `laravel-http`, or the name you gave the middleware. `stripe` if you use [optional Stripe support](#optional-stripe-support). |
| `app`                | `app.name`.                                                       |
| `environment`        | `app.env`.                                                        |
| `hostname`           | The server's hostname.                                            |
| `outcome`            | `success`, `http_error` (status 400 or above) or `connection_failed`. |
| `trace_id`           | A UUID shared by every call in the same request, job or command. Queued jobs inherit the trace ID of the request or job that dispatched them, so calls can be correlated across the dispatch. |
| `origin`             | `type` (`http`, `job` or `console`) and `name` (route name, job class or command). |
| `user_id`            | The authenticated user's ID, if the user has already been resolved. The recorder never triggers authentication itself. |
| `duration_ms`        | How long the call took.                                           |
| `request`            | `method`, `url`, `host`, `path`, `headers`, `body` and `body_bytes`. |
| `response`           | `status`, `headers`, `body` and `body_bytes`. Null if there was no response. |
| `error`              | The exception message for failed calls. URLs in it are redacted like `request.url`, and any response body the HTTP client appends after the first line is dropped. |

The log level is `info` for success, `warning` for 4xx and `error` for 5xx or a failed connection.

### Redaction

Sensitive values are replaced with `[REDACTED]` before anything is stored.

- Headers are matched by name, case-insensitively.
- Query string values are matched by key, in the logged URL.
- JSON bodies are matched by key at any depth. Form bodies are matched by key, including nested keys such as `user[password]`.
- Bodies without a content type are treated as JSON if they parse as JSON, then as form data if they look like `key=value&...`.
- URLs in exception messages are redacted like the request URL.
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
- Bodies larger than `http.max_payload_bytes` (1 MB by default) are not read or redacted. The body is `[Payload too large]`.
- Binary content types, such as images or PDFs, are stored as `[binary image/png]`.
- Streams that cannot be rewound are stored as `[stream not captured]`, so the recorder never consumes a body your code still needs.

`body_bytes` always holds the real size, when it is known.

Capture has a cost. Every text body up to `http.max_payload_bytes` (1 MB by default) is read and parsed so it can be redacted, on the request's own thread. Lower `OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES` if you capture endpoints with large payloads.

## Optional Stripe support

Stripe support is optional. The package does not require the Stripe SDK, and nothing Stripe-related runs unless you turn it on. Skip this section if your app does not use `stripe/stripe-php`.

The Stripe SDK sends requests through its own HTTP client, not Laravel's, so its calls are not recorded automatically. To record them, call `captureStripe()` after you have configured Stripe, for example in a service provider's `boot()` method:

```php
use Stripe\Stripe;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

Stripe::setApiKey(config('services.stripe.secret'));

OpenObserveLogger::captureStripe();
```

- It wraps whichever HTTP client Stripe is currently using, so call it after any custom client is set.
- It does nothing if HTTP capture is disabled or the Stripe SDK is not installed.
- Calling it twice is safe.
- Stripe calls are recorded with the client name `stripe`, and the secret key in the `Authorization` header is redacted like any other credential.
- Works with `stripe/stripe-php` 16 to 19.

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
composer test
```

Run `composer lint` to check code style (Pint), pending automated refactors (Rector) and static analysis (Larastan, level 8) without changing any files. Use `composer format` and `composer refactor` to apply the fixes.

In your own tests, make sure the channel never ships logs by setting `OPENOBSERVE_URL` to an empty value in `phpunit.xml`:

```xml
<php>
    <env name="OPENOBSERVE_URL" value=""/>
</php>
```

The channel then discards everything. Capture is off by default, so it will not affect your tests.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
