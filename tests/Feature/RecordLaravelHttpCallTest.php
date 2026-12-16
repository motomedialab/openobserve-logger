<?php

declare(strict_types=1);

use Monolog\Logger;
use GuzzleHttp\Client;
use JMac\Testing\Double;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use GuzzleHttp\Promise\Create;
use Monolog\Handler\TestHandler;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Context;
use Illuminate\Queue\Events\JobProcessed;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as ClientRequest;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Motomedialab\OpenObserveLogger\Services\Redactor;
use Illuminate\Http\Client\Response as ClientResponse;
use Motomedialab\OpenObserveLogger\Services\BodyReader;
use Motomedialab\OpenObserveLogger\Support\BufferRegistry;
use Motomedialab\OpenObserveLogger\Support\PendingRequestTimer;
use Motomedialab\OpenObserveLogger\Listeners\RecordLaravelHttpCall;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\CallsExampleApiJob;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\CallsExampleApiThenThrowsJob;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\CallsExampleApiAroundChildJob;

function bindRecorderWithHandler(TestHandler $testHandler): void
{
    config(['openobserve-logger.http.enabled' => true]);

    app()->instance(OutboundRequestRecorder::class, new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$testHandler])));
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
        ->and(Context::getHidden('openobserve_jobs'))->toBeNull();
});

it('flushes and clears the job origin when a job throws', function (): void {
    $history = [];
    captureOpenObserve($history);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    expect(fn () => Bus::dispatch(new CallsExampleApiThenThrowsJob()))->toThrow(RuntimeException::class, 'job failed');

    $payload = json_decode((string) $history[0]['request']->getBody(), true);

    expect($history)->toHaveCount(1)
        ->and($payload[0]['origin'])->toBe(['type' => 'job', 'name' => CallsExampleApiThenThrowsJob::class])
        ->and(Context::getHidden('openobserve_jobs'))->toBeNull();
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
    $recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$testHandler]));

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

it('records how long a failed connection took', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['api.example.test/*' => Http::failedConnection('timed out')]);

    expect(fn () => Http::get('https://api.example.test/slow'))->toThrow(ConnectionException::class);

    expect($this->testHandler->getRecords()[0]->context['duration_ms'])->toBeFloat()->toBeGreaterThanOrEqual(0.0);
});

it('times a failed connection whose exception carries a different request object', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(fn (ClientRequest $request) => Create::rejectionFor(new ConnectException('refused', new Request($request->method(), $request->url()))));

    expect(fn () => Http::post('https://api.example.test/orders'))->toThrow(ConnectionException::class);

    expect($this->testHandler->getRecords()[0]->context['duration_ms'])->toBeFloat();
});

it('rounds the transfer time of a response to two decimal places', function (): void {
    bindRecorderWithHandler($this->testHandler);
    $psrRequest = new Request('GET', 'https://api.example.test/ping');
    $response = new ClientResponse(new Response(200));
    $response->transferStats = new TransferStats($psrRequest, new Response(200), 0.1234567, null, ['total_time' => 0.1234567]);

    resolve(RecordLaravelHttpCall::class)->handle(new ResponseReceived(new ClientRequest($psrRequest), $response));

    expect($this->testHandler->getRecords()[0]->context['duration_ms'])->toBe(123.46);
});

it('forgets request start times once the call is recorded', function (): void {
    bindRecorderWithHandler($this->testHandler);
    $timer = resolve(PendingRequestTimer::class);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    Http::get('https://api.example.test/ping');

    expect($timer->elapsedMs(new Request('GET', 'https://api.example.test/ping')))->toBeNull();
});

it('keeps at most 100 request start times that are matched by method and url', function (): void {
    $timer = new PendingRequestTimer();

    foreach (range(1, 101) as $number) {
        $timer->start(new Request('GET', "https://api.example.test/$number"));
    }

    expect($timer->elapsedMs(new Request('GET', 'https://api.example.test/1')))->toBeNull()
        ->and($timer->elapsedMs(new Request('GET', 'https://api.example.test/2')))->toBeFloat()
        ->and($timer->elapsedMs(new Request('GET', 'https://api.example.test/2')))->toBeNull();
});

it('names the client from the openobserve_client request attribute', function (): void {
    bindRecorderWithHandler($this->testHandler);
    config(['openobserve-logger.http.clients' => ['api.example.test' => 'from-config']]);
    Http::fake([
        'api.example.test/ping' => Http::response('ok'),
        'api.example.test/slow' => Http::failedConnection('timed out'),
    ]);

    Http::withAttributes(['openobserve_client' => 'postcodes'])->get('https://api.example.test/ping');
    rescue(fn () => Http::withAttributes(['openobserve_client' => 'postcodes'])->get('https://api.example.test/slow'), report: false);
    Http::get('https://api.example.test/ping');

    expect(array_map(fn ($record) => $record->context['client'], $this->testHandler->getRecords()))
        ->toBe(['postcodes', 'postcodes', 'from-config']);
})->skip(! method_exists(PendingRequest::class, 'withAttributes'), 'Request attributes need Laravel 12.42 or newer.');

it('does not break the http call when a hook throws', function (): void {
    bindRecorderWithHandler($this->testHandler);
    OpenObserveLogger::recordHttpUsing(fn () => throw new RuntimeException('filter broke'));
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    $emergencyLog = captureErrorLog(function (): void {
        expect(Http::get('https://api.example.test/ping')->body())->toBe('ok');
    });

    expect($this->testHandler->getRecords())->toBeEmpty()
        ->and($emergencyLog)->toContain('OpenObserve HTTP capture failed: filter broke');
});

it('does not listen to the http client when capture_laravel_client is off', function (): void {
    Event::forget(ResponseReceived::class);
    Event::forget(ConnectionFailed::class);
    Event::forget(RequestSending::class);
    config(['openobserve-logger.http.capture_laravel_client' => false]);

    (new OpenObserveLoggerServiceProvider($this->app))->boot();

    expect(Event::hasListeners(ResponseReceived::class))->toBeFalse()
        ->and(Event::hasListeners(ConnectionFailed::class))->toBeFalse()
        ->and(Event::hasListeners(RequestSending::class))->toBeFalse();
});

it('fills in the new http settings when the published config leaves them out', function (): void {
    config(['openobserve-logger' => ['http' => ['enabled' => true]]]);

    (new OpenObserveLoggerServiceProvider($this->app))->register();

    expect(config('openobserve-logger.http'))->toMatchArray([
        'only_hosts' => [],
        'ignore_hosts' => [],
        'ignore_urls' => [],
        'clients' => [],
        'capture_laravel_client' => true,
        'record_bodies' => true,
    ]);
});

it('keeps the parent job as the origin after a sync child job finishes', function (string $child, string $childUrl): void {
    bindRecorderWithHandler($this->testHandler);
    config(['queue.default' => 'sync']);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    Bus::dispatch(new CallsExampleApiAroundChildJob($child));

    $records = array_map(fn ($record): array => [$record->context['request']['path'], $record->context['origin']['name']], $this->testHandler->getRecords());

    expect($records)->toBe([[$childUrl, $child], ['/after-child', CallsExampleApiAroundChildJob::class]])
        ->and(Context::getHidden('openobserve_jobs'))->toBeNull();
})->with([
    'child finishes' => [CallsExampleApiJob::class, '/from-job'],
    'child throws and fails' => [CallsExampleApiThenThrowsJob::class, '/from-failing-job'],
]);

it('starts a queued job with only its own name, whatever stack the payload carried', function (): void {
    bindRecorderWithHandler($this->testHandler);
    Http::fake(['api.example.test/*' => Http::response('ok')]);
    Context::addHidden('openobserve_jobs', ['App\\Jobs\\ParentJob']);
    $job = Double::for(Job::class);
    $job->allows('resolveName')->returns('App\\Jobs\\ChildJob');

    event(new JobProcessing('redis', $job));
    $stackWhileRunning = Context::getHidden('openobserve_jobs');
    Http::get('https://api.example.test/child');
    event(new JobProcessed('redis', $job));

    expect($stackWhileRunning)->toBe(['App\\Jobs\\ChildJob'])
        ->and($this->testHandler->getRecords()[0]->context['origin'])->toBe(['type' => 'job', 'name' => 'App\\Jobs\\ChildJob'])
        ->and(Context::getHidden('openobserve_jobs'))->toBeNull();
});

it('builds a new recorder for each request scope', function (): void {
    $first = resolve(OutboundRequestRecorder::class);

    expect(resolve(OutboundRequestRecorder::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(resolve(OutboundRequestRecorder::class))->not->toBe($first);
});

it('records to the current container rather than the one the listener was registered in', function (): void {
    config(['openobserve-logger.http.enabled' => true]);
    Http::fake(['api.example.test/*' => Http::response('ok')]);

    $sandbox = clone $this->app;
    $sandbox->instance(OutboundRequestRecorder::class, new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$this->testHandler])));
    $sandbox->instance(PendingRequestTimer::class, new PendingRequestTimer());

    Container::setInstance($sandbox);

    try {
        Http::get('https://api.example.test/ping');
    } finally {
        Container::setInstance($this->app);
    }

    expect($this->testHandler->getRecords())->toHaveCount(1);
});
