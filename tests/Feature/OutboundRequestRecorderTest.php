<?php

declare(strict_types=1);

use Monolog\Level;
use Monolog\Logger;
use JMac\Testing\Double;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Psr7\Request;
use Psr\Log\LoggerInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\GenericUser;
use Monolog\Handler\TestHandler;
use GuzzleHttp\Psr7\NoSeekStream;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Context;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\Client\ConnectionException;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Motomedialab\OpenObserveLogger\Services\Redactor;
use Motomedialab\OpenObserveLogger\Services\BodyReader;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;

beforeEach(function (): void {
    $this->originalArgv = $_SERVER['argv'] ?? null;
    config(['openobserve-logger.http.enabled' => true]);

    $this->testHandler = new TestHandler();
    $this->recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$this->testHandler]));
});

afterEach(function (): void {
    if ($this->originalArgv === null) {
        unset($_SERVER['argv']);
    } else {
        $_SERVER['argv'] = $this->originalArgv;
    }
});

it('logs a successful call at info with redacted request and response', function (): void {
    $this->recorder->record(
        'laravel-http',
        new Request('POST', 'https://api.example.test/v1/orders?key=abc', ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'], '{"email":"a@b.test","password":"p"}'),
        new Response(201, ['Content-Type' => 'application/json'], '{"id":1,"access_token":"z"}'),
        123.4,
    );

    $record = $this->testHandler->getRecords()[0];

    expect($record->level)->toBe(Level::Info)
        ->and($record->message)->toBe('POST api.example.test/v1/orders 201')
        ->and($record->context['client'])->toBe('laravel-http')
        ->and($record->context['outcome'])->toBe('success')
        ->and($record->context['request']['url'])->toBe('https://api.example.test/v1/orders?key=%5BREDACTED%5D')
        ->and($record->context['request']['host'])->toBe('api.example.test')
        ->and($record->context['request']['path'])->toBe('/v1/orders')
        ->and($record->context['request']['headers']['Authorization'])->toBe(['[REDACTED]'])
        ->and(json_decode($record->context['request']['body'], true))->toBe(['email' => 'a@b.test', 'password' => '[REDACTED]'])
        ->and($record->context['request']['body_bytes'])->toBe(35)
        ->and($record->context['response']['status'])->toBe(201)
        ->and(json_decode($record->context['response']['body'], true))->toBe(['id' => 1, 'access_token' => '[REDACTED]'])
        ->and($record->context['duration_ms'])->toBe(123.4)
        ->and($record->context['error'])->toBeNull()
        ->and($record->context)->not->toHaveKeys(['level', 'message', '_timestamp', 'app', 'environment', 'hostname']);
});

it('logs 4xx at warning and 5xx at error', function (): void {
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/missing'), new Response(404), 10.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/broken'), new Response(503), 10.0);

    [$clientError, $serverError] = $this->testHandler->getRecords();

    expect($clientError->level)->toBe(Level::Warning)
        ->and($clientError->context['outcome'])->toBe('http_error')
        ->and($serverError->level)->toBe(Level::Error)
        ->and($serverError->context['outcome'])->toBe('http_error');
});

it('logs connection failures at error with no response', function (): void {
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/slow'), null, null, new ConnectionException('timed out'));

    $record = $this->testHandler->getRecords()[0];

    expect($record->level)->toBe(Level::Error)
        ->and($record->message)->toBe('GET api.example.test/slow failed')
        ->and($record->context['outcome'])->toBe('connection_failed')
        ->and($record->context['response'])->toBeNull()
        ->and($record->context['error'])->toBe('timed out');
});

it('does nothing when disabled', function (): void {
    config(['openobserve-logger.http.enabled' => false]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ping'), new Response(200), 1.0);

    expect($this->testHandler->getRecords())->toBeEmpty();
});

it('never throws when the logger throws', function (): void {
    $logger = Double::for(LoggerInterface::class);
    $logger->allows('log')->throws(new RuntimeException('logger down'));
    $recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), $logger);

    expect(fn () => $recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ping'), new Response(200), 1.0))
        ->not->toThrow(Throwable::class);
});

it('records a placeholder for binary bodies without reading them', function (): void {
    $body = Utils::streamFor(str_repeat("\xFF", 100));
    $body->seek(10);

    $this->recorder->record('laravel-http', new Request('GET', 'https://cdn.example.test/image.jpg'), new Response(200, ['Content-Type' => 'image/jpeg'], $body), 1.0);

    expect($this->testHandler->getRecords()[0]->context['response']['body'])->toBe('[binary image/jpeg]')
        ->and($this->testHandler->getRecords()[0]->context['response']['body_bytes'])->toBe(100)
        ->and($body->tell())->toBe(10);
});

it('records a placeholder for content-encoded bodies without reading them', function (): void {
    $requestBody = Utils::streamFor(gzencode('{"password":"hunter2"}'));
    $responseBody = Utils::streamFor(gzencode('{"token":"t"}'));

    $this->recorder->record(
        'laravel-http',
        new Request('POST', 'https://api.example.test/a', ['Content-Type' => 'application/json', 'Content-Encoding' => 'gzip'], $requestBody),
        new Response(200, ['Content-Type' => 'application/json', 'Content-Encoding' => 'br'], $responseBody),
        1.0,
    );

    $context = $this->testHandler->getRecords()[0]->context;

    expect($context['request']['body'])->toBe('[encoded body: gzip]')
        ->and($context['request']['body_bytes'])->toBe($requestBody->getSize())
        ->and($context['response']['body'])->toBe('[encoded body: br]')
        ->and($context['response']['body_bytes'])->toBe($responseBody->getSize())
        ->and($requestBody->tell())->toBe(0);
});

it('reads bodies with an identity content encoding', function (): void {
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/a'), new Response(200, ['Content-Type' => 'application/json', 'Content-Encoding' => 'Identity'], '{"token":"t"}'), 1.0);

    expect($this->testHandler->getRecords()[0]->context['response']['body'])->toBe('{"token":"[REDACTED]"}');
});

it('does not consume a non-seekable body', function (): void {
    $inner = Utils::streamFor('{"streamed":true}');
    $body = new NoSeekStream($inner);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/stream'), new Response(200, ['Content-Type' => 'application/json'], $body), 1.0);

    expect($this->testHandler->getRecords()[0]->context['response']['body'])->toBe('[stream not captured]')
        ->and($inner->tell())->toBe(0)
        ->and($body->getContents())->toBe('{"streamed":true}');
});

it('rewinds a consumed body and restores its position', function (): void {
    $body = Utils::streamFor('{"a":1}');
    $body->getContents();

    $this->recorder->record('laravel-http', new Request('POST', 'https://api.example.test/a', ['Content-Type' => 'application/json'], $body), new Response(204), 1.0);

    expect($this->testHandler->getRecords()[0]->context['request']['body'])->toBe('{"a":1}')
        ->and($body->tell())->toBe(7);
});

it('records a placeholder for bodies over the payload limit', function (): void {
    config(['openobserve-logger.http.max_payload_bytes' => 10]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/big'), new Response(200, ['Content-Type' => 'text/plain'], str_repeat('a', 20)), 1.0);

    expect($this->testHandler->getRecords()[0]->context['response']['body'])->toBe('[Payload too large]')
        ->and($this->testHandler->getRecords()[0]->context['response']['body_bytes'])->toBe(20);
});

it('reads and redacts a body exactly at the payload limit', function (): void {
    $json = '{"token":"t0ken-value"}';
    config(['openobserve-logger.http.max_payload_bytes' => strlen($json)]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/exact'), new Response(200, ['Content-Type' => 'application/json'], $json), 1.0);

    $context = $this->testHandler->getRecords()[0]->context['response'];

    expect($context['body'])->not->toBe('[Payload too large]')
        ->and($context['body'])->not->toContain('t0ken-value')
        ->and($context['body'])->toContain('token')
        ->and($context['body_bytes'])->toBe(strlen($json));
});

it('defaults the payload limit to 1 MB', function (): void {
    $defaults = require __DIR__ . '/../../config/openobserve-logger.php';

    expect($defaults['http']['max_payload_bytes'])->toBe(1048576)
        ->and(config('openobserve-logger.http.max_payload_bytes'))->toBe(1048576);
});

it('truncates after redacting', function (): void {
    config(['openobserve-logger.http.max_body_bytes' => 50]);
    $json = json_encode(['token' => 't0ken-value', 'padding' => str_repeat('x', 160)]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/token'), new Response(200, ['Content-Type' => 'application/json'], $json), 1.0);

    $body = $this->testHandler->getRecords()[0]->context['response']['body'];

    expect(strlen($json))->toBeGreaterThan(150)
        ->and($body)->toEndWith('…[truncated]')
        ->and($body)->not->toContain('t0ken-value')
        ->and($body)->toStartWith('{"token":"[REDACTED]"');
});

it('shares a trace id across calls in one request', function (): void {
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/two'), new Response(200), 1.0);

    [$first, $second] = $this->testHandler->getRecords();

    expect($first->context['trace_id'])->toBeString()->not->toBeEmpty()
        ->and($second->context['trace_id'])->toBe($first->context['trace_id']);
});

it('uses the hidden openobserve trace id', function (): void {
    Context::addHidden('openobserve_trace_id', 'trace-abc');

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['trace_id'])->toBe('trace-abc');
});

it('records the innermost running job as the origin', function (): void {
    Context::addHidden('openobserve_jobs', ['Tests\\Fixtures\\ImportOrders', 'Tests\\Fixtures\\SyncStock']);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['origin'])->toBe(['type' => 'job', 'name' => 'Tests\\Fixtures\\SyncStock']);
});

it('records the console command as the origin', function (): void {
    $_SERVER['argv'] = ['artisan', 'orders:sync'];

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['origin'])->toBe(['type' => 'console', 'name' => 'orders:sync']);
});

it('records the method and path as the origin of an unnamed http request', function (): void {
    $property = new ReflectionProperty($this->app, 'isRunningInConsole');
    $property->setValue($this->app, false);
    $this->app->instance('request', HttpRequest::create('/orders/5', 'POST'));

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['origin'])->toBe(['type' => 'http', 'name' => 'POST /orders/5']);
});

it('records the route name as the origin of a named http request', function (): void {
    $property = new ReflectionProperty($this->app, 'isRunningInConsole');
    $property->setValue($this->app, false);
    Route::get('/orders/{order}', fn () => 'ok')->name('orders.show');
    $request = HttpRequest::create('/orders/5');
    $request->setRouteResolver(fn () => Route::getRoutes()->match($request));
    $this->app->instance('request', $request);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['origin'])->toBe(['type' => 'http', 'name' => 'orders.show']);
});

it('records the id of an already resolved user', function (): void {
    Auth::setUser(new GenericUser(['id' => 7]));

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['user_id'])->toBe(7);
});

it('does not resolve the user to record it', function (): void {
    $resolved = false;
    Auth::viaRequest('probe', function () use (&$resolved): GenericUser {
        $resolved = true;

        return new GenericUser(['id' => 7]);
    });
    config(['auth.guards.probe' => ['driver' => 'probe'], 'auth.defaults.guard' => 'probe']);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($resolved)->toBeFalse()
        ->and($this->testHandler->getRecords()[0]->context['user_id'])->toBeNull();
});

it('records without a user when auth is not bound', function (): void {
    $this->app->offsetUnset('auth');

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context['user_id'])->toBeNull();
});

it('only records hosts matching only_hosts', function (): void {
    config(['openobserve-logger.http.only_hosts' => ['*.algolia.net', 'api.example.test']]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://abc-DSN.Algolia.net/1/indexes'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://other.example.test/one'), new Response(200), 1.0);

    expect(array_map(fn ($record) => $record->context['request']['host'], $this->testHandler->getRecords()))
        ->toBe(['abc-dsn.algolia.net', 'api.example.test']);
});

it('skips hosts matching ignore_hosts, even when they also match only_hosts', function (): void {
    config([
        'openobserve-logger.http.only_hosts' => ['*.example.test'],
        'openobserve-logger.http.ignore_hosts' => ['NOISY.example.test'],
    ]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://noisy.example.test/one'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/one'), new Response(200), 1.0);

    expect($this->testHandler->getRecords())->toHaveCount(1)
        ->and($this->testHandler->getRecords()[0]->context['request']['host'])->toBe('api.example.test');
});

it('skips urls matching ignore_urls on the host and path, ignoring the scheme and query', function (): void {
    config(['openobserve-logger.http.ignore_urls' => ['api.example.test/health*']]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/healthz?check=1'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/orders'), new Response(200), 1.0);

    expect($this->testHandler->getRecords())->toHaveCount(1)
        ->and($this->testHandler->getRecords()[0]->context['request']['path'])->toBe('/orders');
});

it('records body sizes but not bodies when record_bodies is off', function (): void {
    config(['openobserve-logger.http.record_bodies' => false]);

    $this->recorder->record(
        'laravel-http',
        new Request('POST', 'https://api.example.test/a', ['Content-Type' => 'application/json'], Utils::streamFor('{"password":"p"}')),
        new Response(200, ['Content-Type' => 'application/json'], '{"id":1}'),
        1.0,
    );

    $context = $this->testHandler->getRecords()[0]->context;

    expect($context['request']['body'])->toBeNull()
        ->and($context['request']['body_bytes'])->toBe(16)
        ->and($context['response']['body'])->toBeNull()
        ->and($context['response']['body_bytes'])->toBe(8);
});

it('does not read the body streams when record_bodies is off', function (): void {
    config(['openobserve-logger.http.record_bodies' => false]);
    $body = Utils::streamFor('{"a":1}');
    $body->seek(3);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/a'), new Response(200, ['Content-Type' => 'application/json'], $body), 1.0);

    expect($body->tell())->toBe(3)
        ->and($this->testHandler->getRecords()[0]->context['response']['body_bytes'])->toBe(7);
});

it('skips calls rejected by recordHttpUsing and passes it the request, response and client', function (): void {
    $seen = [];
    OpenObserveLogger::recordHttpUsing(function ($request, $response, string $client) use (&$seen): bool {
        $seen[] = [$request->getUri()->getPath(), $response?->getStatusCode(), $client];

        return $response?->getStatusCode() !== 200;
    });

    $this->recorder->record('search', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0);
    $this->recorder->record('search', new Request('GET', 'https://api.example.test/down'), null, null, new RuntimeException('down'));

    expect($seen)->toBe([['/ok', 200, 'search'], ['/down', null, 'search']])
        ->and($this->testHandler->getRecords())->toHaveCount(1)
        ->and($this->testHandler->getRecords()[0]->context['request']['path'])->toBe('/down');
});

it('runs recordHttpUsing after the config filters', function (): void {
    config(['openobserve-logger.http.ignore_hosts' => ['api.example.test']]);
    $called = false;
    OpenObserveLogger::recordHttpUsing(function () use (&$called): bool {
        $called = true;

        return true;
    });

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0);

    expect($called)->toBeFalse()
        ->and($this->testHandler->getRecords())->toBeEmpty();
});

it('clears recordHttpUsing when given null', function (): void {
    OpenObserveLogger::recordHttpUsing(fn (): bool => false);
    OpenObserveLogger::recordHttpUsing(null);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0);

    expect($this->testHandler->getRecords())->toHaveCount(1);
});

it('lets tapHttpRecordUsing change the redacted record', function (): void {
    OpenObserveLogger::tapHttpRecordUsing(function (array $context, $request, $response): array {
        $context['tenant'] = $request->getHeaderLine('X-Tenant');
        $context['response_status_text'] = $response?->getReasonPhrase();
        $context['request']['headers']['X-Tenant'] = ['[REDACTED]'];

        return $context;
    });

    $this->recorder->record(
        'laravel-http',
        new Request('GET', 'https://api.example.test/ok', ['X-Tenant' => 'acme', 'Authorization' => 'Bearer t']),
        new Response(200),
        1.0,
    );

    $context = $this->testHandler->getRecords()[0]->context;

    expect($context['tenant'])->toBe('acme')
        ->and($context['response_status_text'])->toBe('OK')
        ->and($context['request']['headers']['X-Tenant'])->toBe(['[REDACTED]'])
        ->and($context['request']['headers']['Authorization'])->toBe(['[REDACTED]']);
});

it('clears tapHttpRecordUsing when given null', function (): void {
    OpenObserveLogger::tapHttpRecordUsing(fn (array $context): array => [...$context, 'tapped' => true]);
    OpenObserveLogger::tapHttpRecordUsing(null);

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0);

    expect($this->testHandler->getRecords()[0]->context)->not->toHaveKey('tapped');
});

it('skips the call and reports to the emergency log when a hook throws', function (string $hook): void {
    OpenObserveLogger::{$hook}(fn () => throw new RuntimeException("$hook exploded"));

    $emergencyLog = captureErrorLog(fn () => expect(fn () => $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0))
        ->not->toThrow(Throwable::class));

    expect($this->testHandler->getRecords())->toBeEmpty()
        ->and($emergencyLog)->toContain("OpenObserve HTTP capture failed: $hook exploded");
})->with(['recordHttpUsing', 'tapHttpRecordUsing']);

it('names laravel-http calls from the clients map, first match winning', function (): void {
    config(['openobserve-logger.http.clients' => ['*.algolia.net' => 'algolia', '*.net' => 'other', 'api.postcodes.io' => 'postcodes']]);

    $this->recorder->record('laravel-http', new Request('GET', 'https://abc-dsn.algolia.net/1/indexes'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://API.postcodes.io/postcodes'), new Response(200), 1.0);
    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0);
    $this->recorder->record('search-sdk', new Request('GET', 'https://abc-dsn.algolia.net/1/indexes'), new Response(200), 1.0);

    expect(array_map(fn ($record) => $record->context['client'], $this->testHandler->getRecords()))
        ->toBe(['algolia', 'postcodes', 'laravel-http', 'search-sdk']);
});

it('passes the mapped client name to recordHttpUsing', function (): void {
    config(['openobserve-logger.http.clients' => ['api.example.test' => 'example']]);
    $clients = [];
    OpenObserveLogger::recordHttpUsing(function ($request, $response, string $client) use (&$clients): bool {
        $clients[] = $client;

        return true;
    });

    $this->recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ok'), new Response(200), 1.0);

    expect($clients)->toBe(['example']);
});

it('reports each distinct capture failure to the emergency log once', function (): void {
    $logger = Double::for(LoggerInterface::class);
    $logger->allows('log')->throws(new RuntimeException('logger down'));
    $recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), $logger);

    $emergencyLog = captureErrorLog(function () use ($recorder): void {
        $recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ping'), new Response(200), 1.0);
        $recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ping'), new Response(200), 1.0);
        OpenObserveLogger::recordHttpUsing(fn () => throw new RuntimeException('filter broke'));
        $recorder->record('laravel-http', new Request('GET', 'https://api.example.test/ping'), new Response(200), 1.0);
    });

    expect(substr_count($emergencyLog, 'OpenObserve HTTP capture failed: logger down'))->toBe(1)
        ->and(substr_count($emergencyLog, 'OpenObserve HTTP capture failed: filter broke'))->toBe(1);
});

it('clears both hooks with flushState', function (): void {
    OpenObserveLogger::recordHttpUsing(fn (): bool => false);
    OpenObserveLogger::tapHttpRecordUsing(fn (array $record): array => $record);

    OpenObserveLogger::flushState();

    expect(OpenObserveLogger::httpRecordFilter())->toBeNull()
        ->and(OpenObserveLogger::httpRecordTap())->toBeNull();
});
