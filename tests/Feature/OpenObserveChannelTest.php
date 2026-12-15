<?php

declare(strict_types=1);

use Monolog\Level;
use GuzzleHttp\Client;
use Monolog\LogRecord;
use JMac\Testing\Double;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Illuminate\Queue\Jobs\SyncJob;
use Monolog\Handler\BufferHandler;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\Events\JobFailed;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;
use Motomedialab\OpenObserveLogger\Logging\EmergencyReporter;
use Motomedialab\OpenObserveLogger\Logging\OpenObserveHandler;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\LogToOpenObserve;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;

function bindOpenObserveClient(array $responses, array &$history): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    app()->instance('openobserve-logger.client', new Client(['handler' => $stack, 'http_errors' => false]));
}

function captureErrorLog(Closure $callback): string
{
    $emergencyLog = tempnam(sys_get_temp_dir(), 'o2');
    config(['logging.channels.emergency.path' => $emergencyLog]);

    try {
        $callback();

        return (string) file_get_contents($emergencyLog);
    } finally {
        unlink($emergencyLog);
    }
}

function ingestedDocuments(array $history, int $index = 0): array
{
    return json_decode((string) $history[$index]['request']->getBody(), true);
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

    $emergencyLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('x');

        expect(fn () => Log::channel('openobserve')->getLogger()->close())->not->toThrow(Throwable::class);
    });

    expect($emergencyLog)->toContain('OpenObserve ingest failed');
});

it('treats non-2xx responses as failures without throwing', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    $emergencyLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('x');

        expect(fn () => Log::channel('openobserve')->getLogger()->close())->not->toThrow(Throwable::class);
    });

    expect($history)->toHaveCount(1)
        ->and($emergencyLog)->toContain('OpenObserve ingest failed');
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

it('normalises exceptions in the context', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->error('x', ['exception' => new RuntimeException('boom', 5)]);
    Log::channel('openobserve')->getLogger()->close();

    $exception = ingestedDocuments($history)[0]['exception'];

    expect($exception)->toMatchArray(['class' => RuntimeException::class, 'message' => 'boom', 'code' => 5])
        ->and($exception['file'])->toContain('OpenObserveChannelTest.php')
        ->and($exception['trace'])->toBeArray()->not->toBeEmpty();
});

it('skips a record that cannot be encoded and sends the rest of the batch', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);
    $unencodable = new class () implements JsonSerializable {
        public function jsonSerialize(): array
        {
            return ['ratio' => NAN];
        }
    };

    $errorLog = captureErrorLog(function () use ($unencodable): void {
        Log::channel('openobserve')->info('first');
        Log::channel('openobserve')->info('broken', ['value' => $unencodable, 'stream' => fopen('php://memory', 'r')]);
        Log::channel('openobserve')->info('last');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($history)->toHaveCount(1)
        ->and(array_column(ingestedDocuments($history), 'message'))->toBe(['first', 'last'])
        ->and($errorLog)->toContain('OpenObserve skipped a log record');
});

it('normalises resources and non-finite floats', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('x', ['stream' => fopen('php://memory', 'r'), 'ratio' => NAN]);
    Log::channel('openobserve')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toMatchArray(['stream' => '[resource(stream)]', 'ratio' => 'NaN']);
});

it('drops records below the channel level', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.errors' => ['driver' => 'openobserve', 'level' => 'error'],
    ]);

    Log::channel('errors')->info('quiet');
    Log::channel('errors')->error('loud');
    Log::channel('errors')->getLogger()->close();

    expect($history)->toHaveCount(1)
        ->and(array_column(ingestedDocuments($history), 'message'))->toBe(['loud']);
});

it('drops records below the handler level in a batch', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    $handler = new OpenObserveHandler(app('openobserve-logger.client'), 'https://o2.example.test/api/default/default/_json', '', '', app(EmergencyReporter::class), level: Level::Error);

    $handler->handleBatch([
        new LogRecord(new DateTimeImmutable(), 'test', Level::Info, 'quiet'),
        new LogRecord(new DateTimeImmutable(), 'test', Level::Error, 'loud'),
    ]);

    expect(array_column(ingestedDocuments($history), 'message'))->toBe(['loud']);
});

it('sends nothing when every record in a batch is below the handler level', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    $handler = new OpenObserveHandler(app('openobserve-logger.client'), 'https://o2.example.test/api/default/default/_json', '', '', app(EmergencyReporter::class), level: Level::Error);

    $handler->handleBatch([new LogRecord(new DateTimeImmutable(), 'test', Level::Info, 'quiet')]);

    expect($history)->toBeEmpty();
});

it('keeps the fixed fields when the context uses the same keys', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('real', ['message' => 'fake', 'level' => 'x', '_timestamp' => 1]);
    Log::channel('openobserve')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toMatchArray(['message' => 'real', 'level' => 'INFO'])
        ->and(ingestedDocuments($history)[0]['_timestamp'])->toBeGreaterThan(1_000_000_000_000_000);
});

it('pauses sends after a failure until the cooldown passes', function (mixed $failure): void {
    $history = [];
    bindOpenObserveClient([$failure, new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);
    $logger = Log::channel('openobserve');

    $errorLog = captureErrorLog(function () use ($logger, &$history): void {
        $logger->info('fails');
        $logger->getLogger()->close();
        $logger->info('skipped');
        $logger->getLogger()->close();
        expect($history)->toHaveCount(1);

        $this->travel(29)->seconds();
        $logger->info('still skipped');
        $logger->getLogger()->close();
        expect($history)->toHaveCount(1);

        $this->travel(2)->seconds();
        $logger->info('sent');
        $logger->getLogger()->close();
    });

    expect($history)->toHaveCount(2)
        ->and(array_column(ingestedDocuments($history, 1), 'message'))->toBe(['sent'])
        ->and(substr_count($errorLog, 'OpenObserve ingest failed'))->toBe(1);
})->with([
    'connection error' => fn () => new ConnectException('down', new Request('POST', '/')),
    'server error' => fn () => new Response(500),
]);

it('lets a channel override the failure cooldown', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.eager' => ['driver' => 'openobserve', 'failure_cooldown' => 0],
    ]);

    captureErrorLog(function (): void {
        Log::channel('eager')->info('fails');
        Log::channel('eager')->getLogger()->close();
        Log::channel('eager')->info('sent');
        Log::channel('eager')->getLogger()->close();
    });

    expect($history)->toHaveCount(2);
});

it('reports a buffer flush failure to the emergency log', function (): void {
    $buffer = Double::for(BufferHandler::class);
    $buffer->allows('flush')->throws(new RuntimeException('flush boom'));
    $registry = app(BufferRegistry::class);
    $registry->track($buffer);

    $emergencyLog = captureErrorLog(fn () => expect(fn () => $registry->flush())->not->toThrow(Throwable::class));

    expect($emergencyLog)->toContain('OpenObserve buffer flush failed: flush boom');
});

it('does not throw when the emergency path cannot be written', function (string $path): void {
    config(['logging.channels.emergency.path' => $path]);
    $previous = ini_set('error_log', $fallback = tempnam(sys_get_temp_dir(), 'o2'));

    try {
        expect(fn () => app(EmergencyReporter::class)->report('something failed', new RuntimeException('boom')))->not->toThrow(Throwable::class)
            ->and(file_get_contents($fallback))->toContain('something failed');
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($fallback);
    }
})->with([
    'a directory' => fn () => sys_get_temp_dir(),
    'a missing directory' => '/nonexistent/dir/file.log',
]);
