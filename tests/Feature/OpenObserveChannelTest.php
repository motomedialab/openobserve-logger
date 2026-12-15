<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Illuminate\Queue\Jobs\SyncJob;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\Events\JobFailed;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\LogToOpenObserve;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;

function bindOpenObserveClient(array $responses, array &$history): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    app()->instance('openobserve-logger.client', new Client(['handler' => $stack, 'http_errors' => false]));
}

it('posts buffered records to the json ingest endpoint in one request', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test', 'openobserve-logger.username' => 'user', 'openobserve-logger.password' => 'pass']);

    $logger = Log::channel('openobserve');
    $logger->info('GET api.example.test /a 200', ['outcome' => 'success']);
    $logger->warning('GET api.example.test /b 404', ['outcome' => 'http_error']);
    expect($history)->toHaveCount(0);

    $logger->getLogger()->close();

    $payload = json_decode((string) $history[0]['request']->getBody(), true);

    expect($history)->toHaveCount(1)
        ->and((string) $history[0]['request']->getUri())->toBe('https://o2.example.test/api/default/default/_json')
        ->and($history[0]['request']->getHeaderLine('Authorization'))->toStartWith('Basic ')
        ->and($payload)->toHaveCount(2)
        ->and($payload[1])->toMatchArray(['level' => 'WARNING', 'outcome' => 'http_error'])
        ->and($payload[0]['_timestamp'])->toBeInt()->toBeGreaterThan(1_000_000_000_000_000);
});

it('swallows ingest failures', function (): void {
    $history = [];
    bindOpenObserveClient([new ConnectException('down', new Request('POST', '/'))], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);
    $errorLog = tempnam(sys_get_temp_dir(), 'o2');
    $previous = ini_set('error_log', $errorLog);

    Log::channel('openobserve')->info('x');

    try {
        expect(fn () => Log::channel('openobserve')->getLogger()->close())->not->toThrow(Throwable::class)
            ->and(file_get_contents($errorLog))->toContain('OpenObserve ingest failed');
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($errorLog);
    }
});

it('treats non-2xx responses as failures without throwing', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);
    $errorLog = tempnam(sys_get_temp_dir(), 'o2');
    $previous = ini_set('error_log', $errorLog);

    Log::channel('openobserve')->info('x');

    try {
        expect(fn () => Log::channel('openobserve')->getLogger()->close())->not->toThrow(Throwable::class)
            ->and($history)->toHaveCount(1)
            ->and(file_get_contents($errorLog))->toContain('OpenObserve ingest failed');
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($errorLog);
    }
});

it('sends records containing invalid utf-8', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('x', ['body' => "\xB1\x31"]);
    Log::channel('openobserve')->getLogger()->close();

    expect($history)->toHaveCount(1)
        ->and(json_decode((string) $history[0]['request']->getBody(), true))->toHaveCount(1);
});

it('sends no auth header without a username', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test', 'openobserve-logger.username' => null]);

    Log::channel('openobserve')->info('x');
    Log::channel('openobserve')->getLogger()->close();

    expect($history[0]['request']->hasHeader('Authorization'))->toBeFalse();
});

it('uses a null handler when no url is configured', function (): void {
    config(['openobserve-logger.url' => null]);

    expect(Log::channel('openobserve')->getLogger()->getHandlers()[0])->toBeInstanceOf(NullHandler::class);
});

it('registers a default openobserve channel only when the app has none', function (): void {
    expect(config('logging.channels.openobserve'))->toBe(['driver' => 'openobserve']);

    $preset = ['driver' => 'single', 'path' => '/tmp/openobserve.log'];
    config(['logging.channels.openobserve' => $preset]);
    (new OpenObserveLoggerServiceProvider(app()))->register();

    expect(config('logging.channels.openobserve'))->toBe($preset);
});

it('lets a channel override the stream and url', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.audit' => ['driver' => 'openobserve', 'stream' => 'audit_stream'],
        'logging.channels.elsewhere' => ['driver' => 'openobserve', 'url' => 'https://other.example.test/'],
    ]);

    Log::channel('audit')->info('x');
    Log::channel('audit')->getLogger()->close();
    Log::channel('elsewhere')->info('y');
    Log::channel('elsewhere')->getLogger()->close();

    expect((string) $history[0]['request']->getUri())->toBe('https://o2.example.test/api/default/audit_stream/_json')
        ->and((string) $history[1]['request']->getUri())->toBe('https://other.example.test/api/default/default/_json')
        ->and(Log::channel('audit')->getLogger()->getName())->toBe('audit_stream');
});

it('flushes every tracked openobserve buffer', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.audit' => ['driver' => 'openobserve', 'stream' => 'audit_stream'],
    ]);

    Log::channel('openobserve')->info('x');
    Log::channel('audit')->info('y');
    expect($history)->toHaveCount(0);

    resolve(BufferRegistry::class)->flush();

    expect($history)->toHaveCount(2)
        ->and(array_map(fn (array $transaction): string => $transaction['request']->getUri()->getPath(), $history))
        ->toEqualCanonicalizing(['/api/default/default/_json', '/api/default/audit_stream/_json']);
});

it('flushes buffers after a queued job', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test', 'queue.default' => 'sync']);

    Log::channel('openobserve')->info('before the job');
    expect($history)->toHaveCount(0);

    dispatch(new LogToOpenObserve('inside the job'));

    expect($history)->toHaveCount(1)
        ->and(array_column(json_decode((string) $history[0]['request']->getBody(), true), 'message'))->toBe(['before the job', 'inside the job']);
});

it('flushes buffers when the app terminates', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('x');
    expect($history)->toHaveCount(0);

    $this->app->terminate();

    expect($history)->toHaveCount(1);
});

it('flushes buffers when a job throws or fails', function (string $event): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('x');
    expect($history)->toHaveCount(0);

    event(new $event('sync', new SyncJob(app(), '{}', 'sync', 'default'), new RuntimeException('boom')));

    expect($history)->toHaveCount(1);
})->with([JobExceptionOccurred::class, JobFailed::class]);

it('falls back to the package buffer limit when a channel sets one below 1', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.buffer_limit' => 2,
        'logging.channels.unbounded' => ['driver' => 'openobserve', 'buffer_limit' => 0],
    ]);

    Log::channel('unbounded')->info('a');
    Log::channel('unbounded')->info('b');
    Log::channel('unbounded')->info('c');

    expect($history)->toHaveCount(1)
        ->and(json_decode((string) $history[0]['request']->getBody(), true))->toHaveCount(2);
});

it('keeps the default channel config serialisable', function (): void {
    expect(config('logging.channels.openobserve'))->not->toBeEmpty()->each->toBeScalar();
});
