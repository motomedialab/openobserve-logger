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
| `OPENOBSERVE_TIMEOUT` | `2` | Seconds to wait for OpenObserve to respond. |
| `OPENOBSERVE_CONNECT_TIMEOUT` | `0.5` | Seconds to wait for a connection to OpenObserve. |
| `OPENOBSERVE_BUFFER_LIMIT` | `50` | How many records are held before a batch is sent. `0` means no limit. See [The buffer limit](#the-buffer-limit). |
| `OPENOBSERVE_LEVEL` | `debug` | The lowest level that is sent. Anything below it is dropped. |
| `OPENOBSERVE_FAILURE_COOLDOWN` | `30` | Seconds to stop sending after a failed ingest. `0` turns this off. |
| `OPENOBSERVE_COOLDOWN_STORE` | none | The cache store that shares the cooldown between requests and processes. Empty uses your default cache store. `memory` keeps it in each PHP process. See [When OpenObserve is unreachable](#when-openobserve-is-unreachable). |
| `OPENOBSERVE_COMPRESS` | `true` | Gzips each ingest request. Set to `false` to send plain JSON. |
| `OPENOBSERVE_MAX_BATCH_BYTES` | `1048576` | The most JSON sent in one request (1 MB), measured before compression. Bigger batches are split. `0` means no limit. |
| `OPENOBSERVE_CONTEXT_KEY` | none | Nests the log context under this field instead of spreading it. See [Nesting the context](#nesting-the-context). |
| `OPENOBSERVE_HTTP_CAPTURE` | `false` | Turns on recording of outbound HTTP calls. |
| `OPENOBSERVE_HTTP_CAPTURE_CHANNEL` | `openobserve` | The log channel recorded calls are written to. |
| `OPENOBSERVE_HTTP_MAX_BODY_BYTES` | `65536` | The most of each body that is stored (64 KB). |
| `OPENOBSERVE_HTTP_MAX_PAYLOAD_BYTES` | `1048576` | Bodies bigger than this (1 MB) are not read at all. |
| `OPENOBSERVE_HTTP_CAPTURE_LARAVEL` | `true` | Records calls made with Laravel's `Http` client. Set to `false` to record only Guzzle and Stripe calls. |
| `OPENOBSERVE_HTTP_RECORD_BODIES` | `true` | Stores request and response bodies. Set to `false` to store only their size. |

### Settings in the published config file

Every environment variable above has a matching key in the config file, such as `timeout` for `OPENOBSERVE_TIMEOUT`.

These settings have no environment variable:

| Key | Default | What it does |
|---|---|---|
| `headers` | `[]` | Extra HTTP headers sent with every ingest, such as Cloudflare Access headers. |
| `guzzle` | `[]` | Extra [Guzzle request options](https://docs.guzzlephp.org/en/stable/request-options.html), such as `proxy` or `verify`. |
| `fields` | `[]` | Extra fields added to every record. See [Adding fields to every record](#adding-fields-to-every-record). |
| `http.redact` | `[]` | Extra headers, query keys and body keys to redact, on top of the defaults. See [Redaction](#redaction). |
| `http.redact_except` | `[]` | Default entries you want to stop redacting. See [Redaction](#redaction). |
| `http.only_hosts` | `[]` | Only record calls to these hosts. Empty records every host. See [Choosing which calls are recorded](#choosing-which-calls-are-recorded). |
| `http.ignore_hosts` | `[]` | Never record calls to these hosts. |
| `http.ignore_urls` | `[]` | Never record calls to these URLs, written as `host/path`. |
| `http.clients` | `[]` | Client names for Laravel `Http` calls, by host. See [Naming clients](#naming-clients). |

For example, to reach OpenObserve behind Cloudflare Access, through a proxy:

```php
// config/openobserve-logger.php

'headers' => [
    'CF-Access-Client-Id' => env('CF_ACCESS_CLIENT_ID'),
    'CF-Access-Client-Secret' => env('CF_ACCESS_CLIENT_SECRET'),
],

'guzzle' => [
    'proxy' => 'http://proxy.internal:3128',
],
```

Things to know:

- The package always sends `Content-Type: application/json`. A `Content-Type` in `headers` is ignored.
- The package sets `Content-Encoding` itself, based on `compress`. A `Content-Encoding` in `headers` is ignored.
- Set timeouts with `timeout` and `connect_timeout`, not inside `guzzle`.
- Set headers with `headers`, not inside `guzzle`.
- If `OPENOBSERVE_USERNAME` is set, the package sends the basic auth header itself.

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

Every record has these fixed fields:

| Field | What it holds |
|---|---|
| `_timestamp` | When the record was written, in microseconds. |
| `level` | The level name, such as `INFO` or `ERROR`. |
| `message` | The log message. |
| `extra` | Anything added by Monolog processors. |
| `channel` | The Monolog channel name. This is the stream name, unless the channel sets `name`. |

Every record also has these default fields:

| Field | What it holds |
|---|---|
| `app` | Your `app.name`. |
| `environment` | Your `app.env`. |
| `hostname` | The server's hostname. |

Each key in the log context becomes its own top-level field.
To nest the context under one field instead, see [Nesting the context](#nesting-the-context).

### Which value wins

When two sources use the same field name, the later one in this list wins:

1. The default fields (`app`, `environment`, `hostname`).
2. The package `fields`.
3. The channel `fields`.
4. The log context.
5. The fixed fields (`_timestamp`, `level`, `message`, `extra`, `channel`).

So the log context can override `app` or one of your `fields`.
It can never overwrite a fixed field.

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
- `timeout`
- `connect_timeout`
- `buffer_limit`
- `level`
- `failure_cooldown`
- `cooldown_store`
- `compress`
- `max_batch_bytes`
- `context_key`
- `headers`
- `guzzle`
- `fields`

Anything you leave out comes from the package config.

`headers`, `guzzle` and `fields` are merged with the package config key by key, and the channel's value wins.
Every other setting replaces the package value.

Channels also accept Laravel's standard channel options:

- `name`
- `formatter` and `formatter_with`
- `processors`
- `tap`

See [Customising records](#customising-records) for how to use them.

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

### Customising records

#### Adding fields to every record

Use `fields` to add your own fields to every record.

Set them in the package config for every channel, or on a single channel:

```php
// config/logging.php

'payments' => [
    'driver' => 'openobserve',
    'stream' => 'payments',
    'fields' => ['team' => 'payments', 'region' => 'eu'],
],
```

See [Which value wins](#which-value-wins) for what happens when names clash.

#### Nesting the context

By default, each context key becomes its own top-level field.

OpenObserve gives each field a column type the first time it sees it.
If two parts of your app log the same key with different types, such as `id` as a number in one place and a string in another, the second one can clash.

To avoid this, set `OPENOBSERVE_CONTEXT_KEY` (or `context_key` on a channel) to nest all context under one field:

```dotenv
OPENOBSERVE_CONTEXT_KEY=context
```

`Log::info('Paid', ['order_id' => 5])` is then stored as `context.order_id`, not `order_id`.

A record with no context has no `context` field.

> **Tip**
> To keep the context spread out on one channel while the package config nests it, set `'context_key' => ''` on that channel.

#### Changing the channel name

The `channel` field and the Monolog channel name are the channel's `stream` by default.

Set `name` to use something else:

```php
// config/logging.php

'audit' => [
    'driver' => 'openobserve',
    'stream' => 'audit',
    'name' => 'audit-trail',
],
```

#### Using your own formatter

Set `formatter` to any Monolog formatter class, and `formatter_with` to its constructor arguments.
This works the same way as Laravel's own `monolog` driver.

```php
// config/logging.php

use Monolog\Formatter\LineFormatter;

'lines' => [
    'driver' => 'openobserve',
    'formatter' => LineFormatter::class,
    'formatter_with' => ['format' => '%level_name%: %message%'],
],
```

What is sent depends on what the formatter returns:

| Formatter returns | What is sent |
|---|---|
| An array | That array, as the whole record. |
| A string holding a JSON object, such as from `JsonFormatter` | That JSON, as the whole record. |
| Any other string, such as from `LineFormatter` | The normal record, with `message` set to the formatted string. |

Leave `formatter` out, or set it to `default`, to keep the package formatter.

> **Note**
> With an array or JSON object formatter, the record is exactly what the formatter returns.
> The fixed and default fields are only added if the formatter adds them.

#### Adding processors

Set `processors` to a list of Monolog processor classes.

Use the `processor` and `with` form to pass constructor arguments:

```php
// config/logging.php

use Monolog\Processor\TagProcessor;
use Monolog\Processor\ProcessIdProcessor;

'processed' => [
    'driver' => 'openobserve',
    'processors' => [
        ProcessIdProcessor::class,
        ['processor' => TagProcessor::class, 'with' => ['tags' => ['checkout']]],
    ],
],
```

Whatever a processor adds lands in the record's `extra` field.

#### Using a tap

Laravel's `tap` option works too.

A tap can set a formatter, or push processors onto the channel's handlers:

```php
// config/logging.php

'tapped' => [
    'driver' => 'openobserve',
    'tap' => [App\Logging\CustomiseOpenObserve::class],
],
```

```php
namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\LineFormatter;

class CustomiseOpenObserve
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->setFormatter(new LineFormatter('[%channel%] %message%'));
        }
    }
}
```

---

## When logs are sent

Records are held in memory and sent as one batch.

A batch is sent:

1. when the buffer reaches `buffer_limit` records (50 by default), unless `buffer_limit` is `0`;
2. after the HTTP response has been sent to the user;
3. after each queue job finishes, whether it succeeds, throws or fails;
4. under Laravel Octane, after each request, task and tick;
5. when PHP shuts down.

Because of step 2, sending logs does not slow down the response your users see.

Because of step 3, records written inside a queue job reach OpenObserve as soon as that job ends, not when the worker stops.

Step 3 uses Laravel's queue events (`JobProcessed`, `JobExceptionOccurred` and `JobFailed`).
Listening to them does not load the queue, so HTTP requests that never touch the queue stay as fast as before.

A queued job (one that implements `ShouldQueue`) fires these events even when it runs straight away, with `dispatchSync()` or the `sync` queue driver.
Its records are sent when it finishes, even if it runs inside another job.

A job that does not implement `ShouldQueue` is different.
`dispatchSync()` and `dispatch()` run it inline, like a normal method call, and no queue events fire.
Its records are not sent when it finishes. They stay in the buffer of the request, job or command that ran it.

### Laravel Octane

Octane keeps your app in memory and handles each request in a fresh copy of it.

The package works with Octane without any setup:

- buffers are sent at the end of every request, task and tick;
- each request records outbound calls to its own copy of the app, never to an earlier one;
- channels that are no longer used can be freed from memory.

> **Note**
> Octane is not a dependency of this package.
> Its events are only listened to when Octane is installed.

### How a batch is sent

Each batch is sent as a JSON array to OpenObserve's `_json` ingest endpoint.

The request body is gzipped, with a `Content-Encoding: gzip` header.
OpenObserve decompresses it before reading it.
If PHP cannot gzip the body, it is sent uncompressed instead.

A batch bigger than `max_batch_bytes` (1 MB by default) is split into several requests, sent one after the other.
The size is measured on the JSON before it is gzipped.
Records keep their order, and a single record bigger than the limit is sent in a request of its own.

> **Note**
> Some proxies and load balancers reject compressed requests.
> If yours does, turn compression off with `OPENOBSERVE_COMPRESS=false`.

### The buffer limit

| `buffer_limit` | What happens |
|---|---|
| A positive number | A batch is sent each time the buffer holds that many records. |
| `0` | No limit. Records are only sent at steps 2 to 5 above. |
| A negative number | Treated as `0`. |
| Left out, or `null`, on a channel | The package `buffer_limit` is used. |

> **Warning**
> With `0`, records stay in memory until a flush point.
> In a long-running process that is never flushed, memory grows with every record until the process stops.
> Use a positive limit there, or flush the buffers yourself as shown below.

### Long-running processes

Queue workers and Octane are flushed for you, as described above.

Other long-running processes, such as `schedule:work` or your own daemons, are not flushed between tasks.

Their records are sent when the buffer fills up or when the process stops.

To send them sooner, flush the buffers yourself:

```php
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

OpenObserveLogger::flush();
```

This sends everything held by every OpenObserve channel.

The package only holds channels weakly.
A channel you build with `Log::build()` or remove with `Log::forgetChannel()` is freed once nothing else uses it.

> **Note**
> Once a channel has written a record, Monolog keeps its buffer until PHP shuts down, so it can send what is left.
> In a long-running process, prefer named channels from `config/logging.php` to building new ones over and over.

---

## When OpenObserve is unreachable

The package never throws an exception into your app.

### When an ingest fails

An ingest fails when OpenObserve cannot be reached, or answers with a status that is not 2xx.

Redirects are not followed, so a 3xx answer is a failure too.
This catches a proxy that sends you to a login page, such as Cloudflare Access.
If your server redirects `http` to `https`, set `OPENOBSERVE_URL` to the `https` URL.
To follow redirects anyway, add `'allow_redirects' => true` to the `guzzle` option.

When that happens:

1. The failure is written to Laravel's emergency log.
2. The records in that request are dropped. They are not retried.
3. If the batch was split into several requests, the requests not yet sent are dropped too.
4. Sends to that OpenObserve endpoint are paused for `failure_cooldown` seconds (30 by default).

During the pause, batches are dropped without trying to connect.
This stops a slow or broken OpenObserve from adding a timeout to every request or job.

Set `failure_cooldown` to `0` to turn the pause off. Every batch then tries to send.

### How the pause is shared

By default, the pause is stored in your app's default cache store.

This means it is shared by every PHP-FPM request, queue worker and Artisan command that uses that cache.
When one of them sees a failure, the others stop sending too, until the pause ends.

Only the process that actually tried the send writes the failure to the emergency log.
So you see roughly one failure per cooldown, not one per request.

Choose where the pause is kept with `cooldown_store`:

| `cooldown_store` | Where the pause is kept |
|---|---|
| Left empty (`null`) | Your app's default cache store. |
| A store name from `config/cache.php`, such as `redis` | That cache store. |
| `memory` | Only inside the PHP process that saw the failure. |

With `memory`, each process pauses on its own.
Under PHP-FPM a new handler is created for every request, so the pause has no effect between requests there.
Use `memory` only if you do not want the package to touch your cache.

The pause applies per OpenObserve endpoint.
Channels that write to the same URL, organisation and stream share one pause.

> **Tip**
> A fast shared store, such as Redis, Memcached or APCu, works best.
> The `array` store is never shared between requests.

> **Warning**
> Avoid the `database` cache store for the cooldown.
> The cooldown is checked before every batch, so it adds a query on your app's own database connection each time.
> That query runs inside any database transaction that is open at the time.
> Use `redis`, `memcached` or `file` instead, for example `OPENOBSERVE_COOLDOWN_STORE=file`.
> The `file` store is shared by every process on one server, but not between servers.
> That is enough to stop one server's PHP-FPM workers all waiting on a broken OpenObserve.

> **Note**
> If the cache store throws an error, the package carries on and keeps the pause in memory for that process instead.
> The cache error is not reported.

### When OpenObserve rejects some records

OpenObserve can accept a request but still reject some of the records in it, for example because a field has the wrong type.

When that happens:

- The rejection is written to the emergency log, such as `OpenObserve rejected 3 of 50 records in stream my-app: <the error from OpenObserve>`.
- Sending is **not** paused, because OpenObserve itself is working.
- The rejected records are not retried.

### What the emergency log message contains

A failed ingest is logged as a warning starting with `OpenObserve ingest failed:`, followed by:

- the error, such as a connection error, or the HTTP status, for example `HTTP 401`;
- the `X-Error-Message` header OpenObserve sent, if there was one;
- the first 300 bytes of the response body, on a single line;
- how many seconds sends are paused for, unless `failure_cooldown` is `0`.

The exception is attached, so its class and stack trace are logged too.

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

These calls are recorded with the client name `laravel-http`, unless you name them.
See [Naming clients](#naming-clients).

To stop recording `Http` calls but keep recording Guzzle and Stripe calls, set:

```dotenv
OPENOBSERVE_HTTP_CAPTURE_LARAVEL=false
```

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
| `client` | The client name. See [Naming clients](#naming-clients). |
| `outcome` | `success`, `http_error` (status 400 or above) or `connection_failed`. |
| `trace_id` | An ID shared by every call in the same request, job or command. |
| `origin` | Where the call came from: `type` (`http`, `job` or `console`) and `name` (route name, job class or command). For a job, this is the queued job that is running, including one run with `dispatchSync()` or the `sync` driver. Once that job returns, calls are recorded against whatever ran it again. A job that does not implement `ShouldQueue` runs inline without queue events, so its calls keep the origin of whatever ran it. |
| `user_id` | The logged-in user's ID, if they have already been loaded. |
| `duration_ms` | How long the call took, in milliseconds, rounded to 2 decimal places. `null` if it is not known. |
| `request` | `method`, `url`, `host`, `path`, `headers`, `body` and `body_bytes`. |
| `response` | `status`, `headers`, `body` and `body_bytes`. `null` if there was no response. |
| `error` | The error message for failed calls, with any URLs in it redacted. |

The record also has the fields every record has, such as `app`, `environment`, `hostname` and `channel`.
See [What a record looks like](#what-a-record-looks-like).

The log level is:

- `info` for a successful call;
- `warning` for a 4xx response;
- `error` for a 5xx response or a failed connection.

For Laravel `Http` calls that get a response, `duration_ms` is the transfer time Guzzle reports.
When there are no transfer stats, such as with `Http::fake()`, it is `null`.
For failed connections it is measured from when the request was sent.

### Choosing which calls are recorded

By default every outbound call is recorded.

Narrow this down in the published config file:

```php
// config/openobserve-logger.php

'http' => [
    'only_hosts' => ['api.stripe.com', '*.algolia.net'],
    'ignore_hosts' => ['*.ingest.sentry.io'],
    'ignore_urls' => ['api.example.com/health*'],
],
```

| Key | What it does |
|---|---|
| `only_hosts` | Only calls to these hosts are recorded. Leave it empty to record every host. |
| `ignore_hosts` | Calls to these hosts are never recorded. |
| `ignore_urls` | Calls to these URLs are never recorded. |

Things to know:

- `*` matches anything, so `*.algolia.net` matches `abc-dsn.algolia.net`.
- Matching ignores upper and lower case.
- `ignore_hosts` wins over `only_hosts`.
- `ignore_urls` is matched against the host and path, such as `api.example.com/health`. The scheme and query string are left out.

#### Leaving out bodies

To store only the size of each body, not its content, set:

```dotenv
OPENOBSERVE_HTTP_RECORD_BODIES=false
```

`body` is then `null` and the body is never read.
`body_bytes` still holds the size, when it is known.

#### Deciding in code

For anything the config cannot express, register a filter.

A service provider's `boot()` method is a good place:

```php
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

OpenObserveLogger::recordHttpUsing(function (RequestInterface $request, ?ResponseInterface $response, string $client): bool {
    // Skip successful Algolia calls.
    return $client !== 'algolia' || $response?->getStatusCode() !== 200;
});
```

Return `false` to skip the call.

`$response` is `null` when the connection failed.
`$client` is the final client name, after [Naming clients](#naming-clients) is applied.

The filter runs after the config filters, so it never sees calls they have already skipped.

Pass `null` to remove the filter.

### Naming clients

Every record has a `client` field, so you can filter by API in OpenObserve.

| Calls made with | Client name |
|---|---|
| Laravel's `Http` client | `laravel-http`, unless you name it as shown below. |
| A Guzzle client using our middleware | The name you pass to `guzzleHandlerStack()` or `guzzleMiddleware()`. |
| Stripe | `stripe`, or the name you pass to `captureStripe()`. See [Optional Stripe support](#optional-stripe-support). |

#### Naming Laravel `Http` calls

The preferred way is to name each request with `withAttributes()`:

```php
Http::withAttributes(['openobserve_client' => 'postcodes'])
    ->get('https://api.postcodes.io/postcodes/SW1A1AA');
```

> **Note**
> `withAttributes()` needs Laravel 12.42 or newer.
> On older versions, use the `http.clients` map below.

You can also name calls by host in the published config file:

```php
// config/openobserve-logger.php

'http' => [
    'clients' => [
        '*.algolia.net' => 'algolia',
        'api.postcodes.io' => 'postcodes',
    ],
],
```

Things to know:

- The map only renames calls that would otherwise be called `laravel-http`.
- A name set with `withAttributes()` wins over the map.
- The first matching pattern wins.
- `*` and upper and lower case work the same way as in [Choosing which calls are recorded](#choosing-which-calls-are-recorded).

### Adding fields or extra redaction

To change a record before it is logged, register a tap:

```php
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

OpenObserveLogger::tapHttpRecordUsing(function (array $record, RequestInterface $request, ?ResponseInterface $response): array {
    $record['tenant'] = $request->getHeaderLine('X-Tenant');

    unset($record['request']['headers']['X-Internal-Id']);

    return $record;
});
```

The tap receives the record **after** redaction, so it can add to the redaction but never undo it.

It must return the array to log.

Pass `null` to remove the tap.

> **Warning**
> Anything you copy from `$request` or `$response` into the record is stored as it is.
> It is not redacted.

### When recording a call fails

Recording never breaks your app's HTTP call.

If recording a call throws, for example because of a broken config value or a filter or tap that throws:

1. That call is not recorded.
2. Your app's call carries on as normal.
3. The error is written to Laravel's emergency log, starting with `OpenObserve HTTP capture failed:`.

Each distinct error is written once per PHP process, so a broken setting cannot flood the log.
After 100 distinct errors in one process, no more are written.

See [Where the emergency log is](#where-the-emergency-log-is).

### Following a call across a queued job

When a request or job dispatches a queued job, the job carries the same `trace_id`.

Its `origin` is always the queued job itself, never the job or request that dispatched it.

Search OpenObserve for one `trace_id` to see every call from the original request and the jobs it started.

### Logged-in users

`user_id` is only filled in if the user has already been loaded.

Recording a call never logs anyone in or loads a user by itself.

---

## Redaction

Sensitive values are replaced with `[REDACTED]` before anything is stored.

### What is checked

- **Headers** are matched by name.
- **Query strings** are matched by key, in the logged URL. Any `user:password@` part is removed.
- **URL fragments** that hold `key=value` pairs, such as `#access_token=abc&state=1`, are matched by key like the query string.
- **URLs in headers** are redacted like the request URL. This covers `Location`, `Content-Location`, `Referer` and `Link`.
- **Error messages** have every URL in them redacted like the request URL. Anything after the first line is dropped.
- **Bodies** are matched by key. How depends on the content type:

| Content type | How the body is checked |
|---|---|
| Anything ending in `json`, such as `application/json`, `text/json` or `application/vnd.api+json` | JSON keys at any depth. If the body is not valid JSON, it is checked as text instead (see below). |
| `application/x-ndjson`, `application/jsonl`, `application/json-seq` and similar | Each line on its own, as JSON. Lines that are not JSON are checked like plain text. |
| `application/x-www-form-urlencoded` | Form keys. |
| Anything containing `xml`, such as `application/xml` or `application/soap+xml` | XML element and attribute names. |
| `text/plain`, other `text/*` types, anything else, or no content type | Checked as JSON if it parses, otherwise as form data if it looks like `key=value&...`, otherwise as XML if it starts with `<`, otherwise as text. |

Form keys match if any part of a nested key is listed.
For example, `password[new]`, `token[0]`, `user[password]` and `auth[client_secret][value]` are all redacted.

A body checked as text has the value after every listed `"key":` and `key=` masked.
This catches secrets in JSON that is cut short or broken, such as `{"password":"hunter2"`, which becomes `{"password":"[REDACTED]"`.

XML elements and attributes match on their name without any namespace prefix.
For example, `<ns:Password>secret</ns:Password>` becomes `<ns:Password>[REDACTED]</ns:Password>`, and `token="abc"` becomes `token="[REDACTED]"`.
Only elements that hold plain text, CDATA or comments are masked. An element that holds other elements is left alone, but its children are still checked.

JSON bodies are decoded and encoded again after redaction, so spacing may change.
Integers too big for PHP, such as 20 digit IDs, are kept exactly as they were.
Invalid UTF-8 is replaced with `�` (the replacement character).

All matching ignores upper and lower case.

> **Note**
> A body is never stored without being checked.
> A JSON body that cannot be decoded, for example because it is cut short or nested more than 512 levels deep, is checked as text instead.
> If PHP's regular expressions give up on an XML or text body, `[body not redacted: too complex]` is stored instead.

> **Warning**
> Secrets in free text are not detected.
> A body is only redacted where the secret sits under a listed key in JSON, form data or XML.
> A sentence such as `your token is abc123` is stored as it is.

### The default lists

**Headers**

`authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `api-key`, `x-api-key`, `x-algolia-api-key`, `accesskey`, `x-goog-api-key`, `x-auth-token`, `x-access-token`, `x-csrf-token`, `x-xsrf-token`, `x-amz-security-token`

**Query keys**

`api_secret`, `access_token`, `id_token`, `key`, `api_key`, `apikey`, `token`, `client_secret`, `password`, `signature`, `sig`, `x-amz-signature`, `x-amz-credential`, `x-amz-security-token`

**Body keys**

`password`, `client_secret`, `access_token`, `refresh_token`, `id_token`, `api_key`, `apikey`, `api_secret`, `secret`, `secret_key`, `private_key`, `token`, `client_assertion`

### Changing the lists

1. Publish the config file.
2. Add entries to `http.redact` to redact more.
3. Add entries to `http.redact_except` to stop redacting a default entry.

```php
// config/openobserve-logger.php

'http' => [
    'redact' => [
        'headers' => ['x-internal-secret'],
        'body' => ['card_number'],
    ],

    'redact_except' => [
        'query' => ['key'],
    ],
],
```

This example redacts `x-internal-secret` headers and `card_number` body keys as well as the defaults.
It also logs the `key` query parameter, which is redacted by default.

Things to know:

- Entries in `http.redact` are **added** to the defaults. You cannot remove a default by leaving it out.
- Entries in `http.redact_except` are removed, even if they are also in `http.redact`.
- Both are matched ignoring upper and lower case.
- Config files published by older versions list the old defaults in `http.redact`. That still works, as the entries just repeat the defaults.
- Any `http` setting you leave out keeps the package default.

> **Tip**
> Only use `http.redact_except` for values that are safe to store, such as a public Google Maps key.

---

## Body limits and placeholders

| Situation | What is stored |
|---|---|
| Body under 64 KB | The whole body, after redaction. |
| Body between 64 KB and 1 MB | The first 64 KB after redaction, ending with `…[truncated]`. |
| Body over 1 MB | `[Payload too large]`. The body is not read or redacted. |
| Binary content, such as an image or PDF | `[binary image/png]`, with the real content type. |
| A stream that cannot be rewound | `[stream not captured]`, so your code can still read it. |
| A body with a `Content-Encoding` other than `identity`, such as gzip | `[encoded body: gzip]`, with the real encoding. The body is not read. |
| An XML or text body too complex to redact safely | `[body not redacted: too complex]`. |
| `OPENOBSERVE_HTTP_RECORD_BODIES=false` | `null`. The body is not read. |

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
  To use another name, pass it in: `OpenObserveLogger::captureStripe('stripe-connect')`.
  Calling it again with a new name renames the client.
- Stripe v2 API bodies are recorded as JSON, the way Stripe sends them, so their keys are redacted like any JSON body.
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

The hooks set with `recordHttpUsing()` and `tapHttpRecordUsing()` are static.
They stay set for the rest of the PHP process, including later tests.

If your tests set them, reset them in `tearDown()`:

```php
use Motomedialab\OpenObserveLogger\OpenObserveLogger;

protected function tearDown(): void
{
    OpenObserveLogger::flushState();

    parent::tearDown();
}
```

`flushState()` removes both hooks.
You can also pass `null` to each one.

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
