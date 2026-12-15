# MotoMediaLab OpenObserve Logger

[![MIT License](https://img.shields.io/badge/License-MIT-green.svg)](https://choosealicense.com/licenses/mit/)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/motomedialab/openobserve-logger.svg?style=flat-square)](https://packagist.org/packages/motomedialab/openobserve-logger)
[![Total Downloads](https://img.shields.io/packagist/dt/motomedialab/openobserve-logger.svg?style=flat-square)](https://packagist.org/packages/motomedialab/openobserve-logger)
[![Tests](https://github.com/motomedialab/openobserve-logger/actions/workflows/tests.yml/badge.svg)](https://github.com/motomedialab/openobserve-logger/actions/workflows/tests.yml)

A buffered Laravel log driver for [OpenObserve](https://openobserve.ai).

It can also record your app's outbound API calls, with credentials redacted.

---

## Contents

1. [What it does](#what-it-does)
2. [Quick start](#quick-start)
3. [Installation](#installation)
4. [Configuration](#configuration)
5. [Logging to OpenObserve](#logging-to-openobserve)
6. [When logs are sent](#when-logs-are-sent)
7. [When OpenObserve is unreachable](#when-openobserve-is-unreachable)
8. [Recording outbound HTTP calls](#recording-outbound-http-calls)
9. [Redaction](#redaction)
10. [Body limits and placeholders](#body-limits-and-placeholders)
11. [Optional Stripe support](#optional-stripe-support)
12. [OpenObserve setup](#openobserve-setup)
13. [Testing](#testing)

---

## What it does

- Adds an `openobserve` log driver and a ready-made `openobserve` channel.

- Holds log records in memory and sends them to OpenObserve in batches.
  A typical request or job makes one ingest call, not one per log line.

- Never throws.
  If OpenObserve is down or slow, the failure is written to Laravel's emergency log and your app carries on.

- Can record every outbound API call your app makes, as a structured log record with credentials redacted.
  This is off by default.

---

## Quick start

**1. Install the package.**

```bash
composer require motomedialab/openobserve-logger
```

**2. Add your OpenObserve details to `.env`.**

```dotenv
OPENOBSERVE_URL=https://openobserve.example.com
OPENOBSERVE_ORGANISATION=default
OPENOBSERVE_STREAM=my-app
OPENOBSERVE_USERNAME=ingest@example.com
OPENOBSERVE_PASSWORD=secret
```

**3. Log something.**

```php
Log::channel('openobserve')->info('Hello from my app');
```

The record appears in the `my-app` stream once the request finishes.

**4. Optionally, record outbound API calls too.**

```dotenv
OPENOBSERVE_HTTP_CAPTURE=true
```

---

## Installation

```bash
composer require motomedialab/openobserve-logger
```

Requirements:

- PHP 8.3 or newer
- Laravel 12 or 13

The service provider is registered automatically.

To publish the config file, run:

```bash
php artisan vendor:publish --tag=openobserve-logger-config
```

This creates `config/openobserve-logger.php`.

You only need to publish it to change the advanced settings or the redaction lists.

---

## Configuration

### Environment variables

| Variable | Default | What it does |
|---|---|---|
| `OPENOBSERVE_URL` | none | Base URL of your OpenObserve instance. If empty, nothing is sent. |
| `OPENOBSERVE_ORGANISATION` | `default` | The OpenObserve organisation. |
| `OPENOBSERVE_STREAM` | `default` | The stream to write to. |
| `OPENOBSERVE_USERNAME` | none | The ingest user's username (basic auth). |
| `OPENOBSERVE_PASSWORD` | none | The ingest user's password. |
| `OPENOBSERVE_HTTP_CAPTURE` | `false` | Turns on recording of outbound HTTP calls. |
| `OPENOBSERVE_HTTP_CAPTURE_CHANNEL` | `openobserve` | The log channel recorded calls are written to. |
| `OPENOBSERVE_HTTP_MAX_BODY_BYTES` | `65536` | The most of each body that is stored (64 KB). |
| `OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES` | `1048576` | Bodies bigger than this (1 MB) are not read at all. |

### Settings in the published config file

| Key | Default | What it does |
|---|---|---|
| `timeout` | `2` | Seconds to wait for OpenObserve to respond. |
| `connect_timeout` | `0.5` | Seconds to wait for a connection to OpenObserve. |
| `buffer_limit` | `50` | How many records are held before a batch is sent. |
| `level` | `debug` | The lowest level that is sent. Anything below it is dropped. |
| `failure_cooldown` | `30` | Seconds to stop sending after a failed ingest. `0` turns this off. |
| `http.redact` | see [Redaction](#redaction) | The headers, query keys and body keys that are redacted. |

> **Note**
> If `OPENOBSERVE_URL` is empty, the channel still works but discards everything.
> This is useful for local development and tests.

---

## Logging to OpenObserve

### The default channel

The package adds a channel called `openobserve` to your logging config.

If your app already defines a channel called `openobserve`, yours is kept and the package does not touch it.

Use the channel like any other:

```php
use Illuminate\Support\Facades\Log;

Log::channel('openobserve')->warning('Payment retry scheduled', ['order_id' => 123]);
```

### Sending all your app logs to OpenObserve

Add `openobserve` to your log stack in `.env`:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=daily,openobserve
```

Your logs now go to both your local files and OpenObserve.

### What a record looks like in OpenObserve

Every record has these four fields:

- `_timestamp`
- `level`
- `message`
- `extra`

Each key in the log context becomes its own top-level field.

If a context key is called `_timestamp`, `level`, `message` or `extra`, it is ignored, so the real values are never overwritten.

Context values are converted the same way Monolog's own formatters do it:

- An exception becomes its `class`, `message`, `code`, `file` and `trace`.
- Dates become strings.
- Resources become a short description.

If a record still cannot be converted to JSON, that one record is skipped and the rest of the batch is still sent.
The skipped record is noted in Laravel's emergency log.

### Writing to more than one stream

Define extra channels with the `openobserve` driver.

Each one can override any of these settings:

- `url`
- `organisation`
- `stream`
- `username`
- `password`
- `buffer_limit`
- `level`
- `failure_cooldown`

Anything you leave out comes from the package config.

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

---

## When logs are sent

Records are held in memory and sent as one batch.

A batch is sent:

1. when the buffer reaches `buffer_limit` records (50 by default);
2. after the HTTP response has been sent to the user;
3. after each queue job finishes, whether it succeeds, throws or fails;
4. when PHP shuts down.

Because of step 2, sending logs does not slow down the response your users see.

Because of step 3, records written inside a queue job reach OpenObserve as soon as that job ends, not when the worker stops.

### Long-running processes

Other long-running processes, such as `schedule:work` or your own daemons, are not flushed between tasks.

Their records are sent when the buffer fills up or when the process stops.

To send them sooner, flush the buffers yourself:

```php
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;

app(BufferRegistry::class)->flush();
```

---

## When OpenObserve is unreachable

The package never throws an exception into your app.

If an ingest fails, because of a connection error or a non-2xx response:

1. The failure is written to Laravel's emergency log.
2. That batch of records is dropped.
3. The channel stops sending for `failure_cooldown` seconds (30 by default) in that PHP process.

During the cooldown, batches are dropped without trying to connect.
This stops a slow or broken OpenObserve from adding a timeout to every request or job.

The failure is reported once per cooldown, not once per batch.

### Where the emergency log is

Laravel's emergency log is the file set in `logging.channels.emergency.path`.

By default this is `storage/logs/laravel.log`.

> **Tip**
> On Kubernetes or Docker, send it to standard error so failures show in your container logs:
>
> ```php
> // config/logging.php
>
> 'emergency' => [
>     'path' => 'php://stderr',
> ],
> ```

---

## Recording outbound HTTP calls

This is off by default.

Turn it on in `.env`:

```dotenv
OPENOBSERVE_HTTP_CAPTURE=true
```

When it is off, nothing is registered and nothing is recorded.

### Calls made with Laravel's HTTP client

Every call made with the `Http` facade is recorded automatically.

There is nothing else to set up.

These calls are recorded with the client name `laravel-http`.

### Calls made by SDKs that use Guzzle

Some SDKs create their own Guzzle client, so Laravel never sees their calls.

To record them, give the SDK a Guzzle client that uses our handler stack.

Pass a name so you can filter on it in OpenObserve:

```php
use GuzzleHttp\Client;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

$client = new Client([
    'handler' => OpenObserveLogger::guzzleHandlerStack('search-provider'),
]);
```

If you already build your own handler stack, push the middleware onto it instead:

```php
$stack->push(OpenObserveLogger::guzzleMiddleware('search-provider'), 'openobserve-logger');
```

### What is recorded for each call

Each call becomes one log record.

The message looks like `POST api.example.com/v1/orders 200`.
If there was no response, it ends with `failed` instead of a status code.

| Field | What it holds |
|---|---|
| `client` | `laravel-http`, or the name you gave the Guzzle middleware. |
| `app` | Your `app.name`. |
| `environment` | Your `app.env`. |
| `hostname` | The server's hostname. |
| `outcome` | `success`, `http_error` (status 400 or above) or `connection_failed`. |
| `trace_id` | An ID shared by every call in the same request, job or command. |
| `origin` | Where the call came from: `type` (`http`, `job` or `console`) and `name` (route name, job class or command). |
| `user_id` | The logged-in user's ID, if they have already been loaded. |
| `duration_ms` | How long the call took, in milliseconds. |
| `request` | `method`, `url`, `host`, `path`, `headers`, `body` and `body_bytes`. |
| `response` | `status`, `headers`, `body` and `body_bytes`. Empty if there was no response. |
| `error` | The error message for failed calls, with any URLs in it redacted. |

The log level is:

- `info` for a successful call;
- `warning` for a 4xx response;
- `error` for a 5xx response or a failed connection.

### Following a call across a queued job

When a request or job dispatches a queued job, the job carries the same `trace_id`.

Search OpenObserve for one `trace_id` to see every call from the original request and the jobs it started.

### Logged-in users

`user_id` is only filled in if the user has already been loaded.

Recording a call never logs anyone in or loads a user by itself.

---

## Redaction

Sensitive values are replaced with `[REDACTED]` before anything is stored.

### What is checked

- **Headers** are matched by name.
- **Query strings** are matched by key, in the logged URL.
- **JSON bodies** are matched by key, at any depth.
- **Form bodies** are matched by key, including nested keys such as `user[password]`.
- **Bodies with no content type** are treated as JSON if they parse as JSON, otherwise as form data if they look like `key=value&...`.
- **Error messages** have any URLs in them redacted the same way as the request URL.

All matching ignores upper and lower case.

> **Warning**
> Other body types, such as plain text or XML, are stored as they are.
> Avoid recording endpoints that return secrets in those formats.

### The default lists

**Headers**

`authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `api-key`, `x-api-key`, `x-algolia-api-key`, `accesskey`, `x-goog-api-key`

**Query keys**

`api_secret`, `access_token`, `key`, `api_key`, `apikey`, `token`, `client_secret`, `password`

**Body keys**

`password`, `client_secret`, `access_token`, `refresh_token`, `id_token`, `api_key`, `apikey`, `secret`, `token`, `client_assertion`

### Changing the lists

1. Publish the config file.
2. Edit `http.redact` in `config/openobserve-logger.php`.

```php
// config/openobserve-logger.php

'http' => [
    'redact' => [
        'headers' => ['authorization', 'cookie', 'x-internal-secret'],
    ],
],
```

Things to know:

- A list you set **replaces** the default list for that key, so copy across any defaults you still want.
- A list you leave out keeps the package default.
- Any `http` setting you leave out keeps the package default.

---

## Body limits and placeholders

| Situation | What is stored |
|---|---|
| Body under 64 KB | The whole body, after redaction. |
| Body between 64 KB and 1 MB | The first 64 KB after redaction, ending with `…[truncated]`. |
| Body over 1 MB | `[Payload too large]`. The body is not read or redacted. |
| Binary content, such as an image or PDF | `[binary image/png]`, with the real content type. |
| A stream that cannot be rewound | `[stream not captured]`, so your code can still read it. |

`body_bytes` always holds the real size, when it is known.

Change the limits with `OPENOBSERVE_HTTP_MAX_BODY_BYTES` and `OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES`.

### Performance

Every text body up to the payload limit is read and checked for secrets while the call is being made.

For normal API payloads of a few KB this takes well under a millisecond.

If you record endpoints with very large payloads, lower `OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES`.

---

## Optional Stripe support

Stripe support is optional.

- The package does not require the Stripe SDK.
- Nothing Stripe-related runs unless you turn it on.
- Skip this section if your app does not use `stripe/stripe-php`.

### Why it needs a separate step

The Stripe SDK sends requests through its own HTTP client, not Laravel's.

Its calls are therefore not recorded automatically.

### Turning it on

Call `captureStripe()` after you have configured Stripe.

A service provider's `boot()` method is a good place:

```php
use Stripe\Stripe;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

Stripe::setApiKey(config('services.stripe.secret'));

OpenObserveLogger::captureStripe();
```

### Things to know

- It wraps whichever HTTP client Stripe is already using, so call it after any custom client is set.
- It does nothing if HTTP capture is turned off, or if the Stripe SDK is not installed.
- Calling it more than once is safe.
- Stripe calls are recorded with the client name `stripe`.
- Your Stripe secret key, sent in the `Authorization` header, is redacted like any other credential.
- It works with `stripe/stripe-php` versions 16 to 19.

---

## OpenObserve setup

The package only needs somewhere to send logs.

In OpenObserve:

1. **Create a stream** for your app, for example `my-app`.
   Set `OPENOBSERVE_STREAM` to its name.

2. **Create an ingest-only user** (a service account) that can write to that stream and nothing else.
   Use its details for `OPENOBSERVE_USERNAME` and `OPENOBSERVE_PASSWORD`.

3. **Set retention and access** for the stream in OpenObserve.
   The package does not manage either.

4. **Allow outbound traffic** from your app's servers to the OpenObserve host.
   For example, add it to your firewall or Kubernetes egress rules.

---

## Testing

### Testing your own app

Make sure your test suite never sends logs to OpenObserve.

Set `OPENOBSERVE_URL` to an empty value in `phpunit.xml`:

```xml
<php>
    <env name="OPENOBSERVE_URL" value=""/>
</php>
```

The channel then discards everything.

HTTP capture is off by default, so it does not affect your tests either.

### Working on this package

Install the dependencies and run the tests:

```bash
composer install
composer test
```

Check code style, refactoring rules and static analysis without changing any files:

```bash
composer lint
```

This runs Pint, Rector and Larastan (level 8).

To apply the fixes:

```bash
composer format
composer refactor
```

---

## License

The MIT License (MIT). Please see the [License File](LICENSE.md) for more information.
