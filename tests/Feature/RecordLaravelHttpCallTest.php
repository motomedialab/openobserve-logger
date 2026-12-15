<?php

declare(strict_types=1);

use Monolog\Logger;
use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Context;
use Illuminate\Http\Client\ConnectionException;
use Motomedialab\OpenObserveLogger\Http\Redactor;
use Illuminate\Http\Client\Events\ResponseReceived;
use Motomedialab\OpenObserveLogger\Http\BodyReader;
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;
use Motomedialab\OpenObserveLogger\Http\OutboundRequestRecorder;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\CallsExampleApiJob;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\CallsExampleApiThenThrowsJob;

function bindRecorderWithHandler(TestHandler $testHandler): void
{
    config(['openobserve-logger.http.enabled' => true]);

    app()->instance(OutboundRequestRecorder::class, new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$testHandler]), app()));
}

function captureOpenObserve(array &$history, int $responses = 1): void
{
    $stack = HandlerStack::create(new MockHandler(array_fill(0, $responses, new Response(200))));
    $stack->push(Middleware::history($history));

    app()->instance('openobserve-logger.client', new Client(['handler' => $stack, 'http_errors' => false]));
    config(['openobserve-logger.url' => 'https://o2.example.test', 'openobserve-logger.compress' => false, 'openobserve-logger.http.enabled' => true, 'queue.default' => 'sync']);
}

function ingestedMessages(array $history): array
{
    return array_merge(...array_map(fn (array $transaction): array => array_column(json_decode((string) $transaction['request']->getBody(), true), 'message'), $history));
}

beforeEach(function (): void {
    $this->testHandler = new TestHandler();
    CallsExampleApiJob::$probe = null;
    CallsExampleApiJob::$probeResult = null;
});

it('records calls made through the http client', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['api.example.test/*' => Http::response(['ok' => true], 200)]);

    Http::withToken('secret')->get('https://api.example.test/ping');

    $records = $this->testHandler->getRecords();

    expect($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe('GET api.example.test/ping 200')
        ->and($records[0]->context['client'])->toBe('laravel-http')
        ->and($records[0]->context['request']['headers']['Authorization'])->toBe(['[REDACTED]'])
        ->and(json_decode($records[0]->context['response']['body'], true))->toBe(['ok' => true]);
});

it('records connection failures from the http client', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['api.example.test/*' => Http::failedConnection('timed out')]);

    expect(fn () => Http::get('https://api.example.test/slow'))->toThrow(ConnectionException::class);

    $record = $this->testHandler->getRecords()[0];

    expect($record->context['outcome'])->toBe('connection_failed')
        ->and($record->context['error'])->toBe('timed out')
        ->and($record->context['response'])->toBeNull();
});

it('redacts secrets in connection failure messages from the http client', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['www.google-analytics.com/*' => Http::failedConnection('cURL error 28: timed out for https://www.google-analytics.com/mp/collect?api_secret=abc&x=1')]);

    expect(fn () => Http::get('https://www.google-analytics.com/mp/collect?api_secret=abc&x=1'))->toThrow(ConnectionException::class);

    $error = $this->testHandler->getRecords()[0]->context['error'];

    expect($error)->toContain('api_secret=%5BREDACTED%5D&x=1')
        ->and($error)->not->toContain('abc');
});

it('records a duration of null when the response has no transfer stats', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    Http::get('https://api.example.test/ping');

    expect($this->testHandler->getRecords())->toHaveCount(1)
        ->and($this->testHandler->getRecords()[0]->context['duration_ms'])->toBeNull();
});

it('captures the request body after guzzle has sent it', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['api.example.test/*' => Http::response('', 201)]);

    Http::post('https://api.example.test/orders', ['a' => 1]);

    expect($this->testHandler->getRecords()[0]->context['request']['body'])->toBe('{"a":1}');
});

it('does not record or build the recorder when disabled', function (): void {
    config(['openobserve-logger.http.enabled' => false]);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    Http::get('https://api.example.test/ping');

    expect(app()->resolved(OutboundRequestRecorder::class))->toBeFalse();
});

it('flushes to openobserve when a queued job finishes', function (): void {
    $history = [];
    captureOpenObserve($history);
    Http::fake(['api.example.test/*' => Http::response('ok')]);
    CallsExampleApiJob::$probe = fn (): int => count($history);

    Bus::dispatch(new CallsExampleApiJob());

    $payload = json_decode((string) $history[0]['request']->getBody(), true);

    expect(CallsExampleApiJob::$probeResult)->toBe(0)
        ->and($history)->toHaveCount(1)
        ->and($payload)->toHaveCount(1)
        ->and($payload[0]['origin'])->toBe(['type' => 'job', 'name' => CallsExampleApiJob::class])
        ->and($payload[0]['app'])->toBe(config('app.name'))
        ->and(Context::getHidden('openobserve_job'))->toBeNull();
});

it('flushes and clears the job origin when a job throws', function (): void {
    $history = [];
    captureOpenObserve($history);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    expect(fn () => Bus::dispatch(new CallsExampleApiThenThrowsJob()))->toThrow(RuntimeException::class, 'job failed');

    $payload = json_decode((string) $history[0]['request']->getBody(), true);

    expect($history)->toHaveCount(1)
        ->and($payload[0]['origin'])->toBe(['type' => 'job', 'name' => CallsExampleApiThenThrowsJob::class])
        ->and(Context::getHidden('openobserve_job'))->toBeNull();
});

it('logs to the configured capture channel', function (): void {
    $history = [];
    captureOpenObserve($history);
    config([
        'openobserve-logger.http.channel' => 'audit',
        'logging.channels.audit' => ['driver' => 'openobserve', 'stream' => 'outbound'],
    ]);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    Http::get('https://api.example.test/ping');
    resolve(BufferRegistry::class)->flush();

    expect($history)->toHaveCount(1)
        ->and((string) $history[0]['request']->getUri())->toBe('https://o2.example.test/api/default/outbound/_json')
        ->and(ingestedMessages($history))->toBe(['GET api.example.test/ping 200']);
});

it('keeps default redaction when the published config has a partial http section', function (): void {
    $published = ['enabled' => true, 'channel' => 'audit'];
    config(['openobserve-logger' => ['http' => $published]]);
    (new OpenObserveLoggerServiceProvider($this->app))->register();
    $testHandler = new TestHandler();
    $recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$testHandler]), app());

    $recorder->record(
        'laravel-http',
        new Request('POST', 'https://api.example.test/a', ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'], '{"password":"p"}'),
        new Response(200),
        1.0,
    );

    $context = $testHandler->getRecords()[0]->context['request'];

    expect($context['headers']['Authorization'])->toBe(['[REDACTED]'])
        ->and(json_decode($context['body'], true))->toBe(['password' => '[REDACTED]']);
});

it('keeps the new defaults when an old published config has full redaction lists and no exceptions', function (): void {
    $published = ['enabled' => true, 'redact' => ['headers' => ['authorization', 'cookie'], 'query' => ['key'], 'body' => ['password']]];
    config(['openobserve-logger' => ['http' => $published]]);
    (new OpenObserveLoggerServiceProvider($this->app))->register();
    $redactor = resolve(Redactor::class);

    expect(config('openobserve-logger.http.redact_except'))->toBe(['headers' => [], 'query' => [], 'body' => []])
        ->and($redactor->headers(['Authorization' => ['a'], 'X-Auth-Token' => ['b']]))->toBe(['Authorization' => ['[REDACTED]'], 'X-Auth-Token' => ['[REDACTED]']])
        ->and($redactor->uri('https://api.example.test/a?key=k&signature=s'))->toBe('https://api.example.test/a?key=%5BREDACTED%5D&signature=%5BREDACTED%5D');
});

it('does not register the listener when disabled at boot', function (): void {
    Event::forget(ResponseReceived::class);
    config(['openobserve-logger.http.enabled' => false]);

    (new OpenObserveLoggerServiceProvider($this->app))->boot();

    expect(Event::hasListeners(ResponseReceived::class))->toBeFalse();
});
