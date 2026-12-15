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
use Monolog\Processor\TagProcessor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Illuminate\Queue\Events\JobFailed;
use Monolog\Processor\ProcessIdProcessor;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;
use Motomedialab\OpenObserveLogger\Logging\EmergencyReporter;
use Motomedialab\OpenObserveLogger\Logging\OpenObserveHandler;
use Motomedialab\OpenObserveLogger\Logging\OpenObserveFormatter;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\LogToOpenObserve;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\UseLineFormatter;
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

it('treats a channel buffer limit of 0 or below as unlimited', function (int $limit): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.buffer_limit' => 2,
        'logging.channels.unbounded' => ['driver' => 'openobserve', 'buffer_limit' => $limit],
    ]);

    Log::channel('unbounded')->info('a');
    Log::channel('unbounded')->info('b');
    Log::channel('unbounded')->info('c');
    expect($history)->toBeEmpty();

    Log::channel('unbounded')->getLogger()->close();

    expect($history)->toHaveCount(1)
        ->and(ingestedDocuments($history))->toHaveCount(3);
})->with([0, -5]);

it('falls back to the package buffer limit when a channel does not set one', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.buffer_limit' => 2,
        'logging.channels.inherits' => ['driver' => 'openobserve', 'buffer_limit' => null],
    ]);

    Log::channel('inherits')->info('a');
    Log::channel('inherits')->info('b');
    Log::channel('inherits')->info('c');

    expect($history)->toHaveCount(1)
        ->and(ingestedDocuments($history))->toHaveCount(2);
});

it('reads the package settings from the environment', function (string $variable, string $value, string $key, mixed $expected): void {
    putenv("$variable=$value");

    try {
        $config = require __DIR__ . '/../../config/openobserve-logger.php';
    } finally {
        putenv($variable);
    }

    expect($config[$key])->toBe($expected);
})->with([
    ['OPENOBSERVE_TIMEOUT', '5', 'timeout', 5.0],
    ['OPENOBSERVE_CONNECT_TIMEOUT', '1.5', 'connect_timeout', 1.5],
    ['OPENOBSERVE_BUFFER_LIMIT', '200', 'buffer_limit', 200],
    ['OPENOBSERVE_LEVEL', 'warning', 'level', 'warning'],
    ['OPENOBSERVE_FAILURE_COOLDOWN', '60', 'failure_cooldown', 60],
    ['OPENOBSERVE_CONTEXT_KEY', 'context', 'context_key', 'context'],
]);

it('keeps the shared http client free of request options', function (): void {
    $client = app('openobserve-logger.client');

    expect($client->getConfig('http_errors'))->toBeFalse()
        ->and($client->getConfig('timeout'))->toBeNull()
        ->and($client->getConfig('connect_timeout'))->toBeNull();
});

it('sends the package request options with every ingest', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.timeout' => 3,
        'openobserve-logger.connect_timeout' => 0.25,
        'openobserve-logger.headers' => ['CF-Access-Client-Id' => 'abc'],
        'openobserve-logger.guzzle' => ['verify' => false],
    ]);

    Log::channel('openobserve')->info('x');
    Log::channel('openobserve')->getLogger()->close();

    expect($history[0]['options'])->toMatchArray(['timeout' => 3.0, 'connect_timeout' => 0.25, 'verify' => false])
        ->and($history[0]['request']->getHeaderLine('CF-Access-Client-Id'))->toBe('abc')
        ->and($history[0]['request']->getHeaderLine('Content-Type'))->toBe('application/json');
});

it('lets a channel override the request options', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.headers' => ['CF-Access-Client-Id' => 'abc', 'CF-Access-Client-Secret' => 'shared'],
        'openobserve-logger.guzzle' => ['verify' => false, 'proxy' => 'http://proxy.example.test'],
        'logging.channels.remote' => [
            'driver' => 'openobserve',
            'timeout' => 10,
            'connect_timeout' => 2,
            'headers' => ['CF-Access-Client-Secret' => 'remote'],
            'guzzle' => ['verify' => true],
        ],
    ]);

    Log::channel('remote')->info('x');
    Log::channel('remote')->getLogger()->close();

    expect($history[0]['options'])->toMatchArray(['timeout' => 10.0, 'connect_timeout' => 2.0, 'verify' => true, 'proxy' => 'http://proxy.example.test'])
        ->and($history[0]['request']->getHeaderLine('CF-Access-Client-Id'))->toBe('abc')
        ->and($history[0]['request']->getHeaderLine('CF-Access-Client-Secret'))->toBe('remote');
});

it('always sends a json content type', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.headers' => ['content-type' => 'text/plain', 'Content-Type' => 'text/plain'],
    ]);

    Log::channel('openobserve')->info('x');
    Log::channel('openobserve')->getLogger()->close();

    expect($history[0]['request']->getHeader('Content-Type'))->toBe(['application/json']);
});

it('adds the app, environment, hostname and channel to every record', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test', 'app.name' => 'Shop', 'app.env' => 'staging']);

    Log::channel('openobserve')->info('x');
    Log::channel('openobserve')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toMatchArray([
        'app' => 'Shop',
        'environment' => 'staging',
        'hostname' => gethostname(),
        'channel' => 'default',
    ]);
});

it('adds the package and channel fields, with the channel and then the context winning', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.fields' => ['team' => 'web', 'region' => 'eu', 'app' => 'renamed'],
        'logging.channels.payments' => ['driver' => 'openobserve', 'fields' => ['team' => 'payments', 'tier' => 1]],
    ]);

    Log::channel('payments')->info('x', ['tier' => 2]);
    Log::channel('payments')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toMatchArray(['app' => 'renamed', 'team' => 'payments', 'region' => 'eu', 'tier' => 2]);
});

it('nests the context under the configured context key', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.context_key' => 'context',
        'logging.channels.flat' => ['driver' => 'openobserve', 'context_key' => ''],
    ]);

    Log::channel('openobserve')->info('x', ['order_id' => 5]);
    Log::channel('openobserve')->getLogger()->close();
    Log::channel('flat')->info('y', ['order_id' => 6]);
    Log::channel('flat')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toHaveKey('context', ['order_id' => 5])->not->toHaveKey('order_id')
        ->and(ingestedDocuments($history, 1)[0])->toHaveKey('order_id', 6);
});

it('uses the channel name option as the monolog channel', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.audit' => ['driver' => 'openobserve', 'name' => 'audit-trail'],
    ]);

    Log::channel('audit')->info('x');
    Log::channel('audit')->getLogger()->close();

    expect(Log::channel('audit')->getLogger()->getName())->toBe('audit-trail')
        ->and(ingestedDocuments($history)[0]['channel'])->toBe('audit-trail');
});

it('applies a configured formatter and keeps the document fields around its output', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.lines' => [
            'driver' => 'openobserve',
            'formatter' => LineFormatter::class,
            'formatter_with' => ['format' => '%level_name%: %message%'],
        ],
    ]);

    Log::channel('lines')->warning('x', ['order_id' => 5]);
    Log::channel('lines')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toMatchArray(['message' => 'WARNING: x', 'level' => 'WARNING', 'order_id' => 5, 'app' => config('app.name')]);
});

it('sends a formatter output that is a json object as it is', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.json' => ['driver' => 'openobserve', 'formatter' => JsonFormatter::class],
    ]);

    Log::channel('json')->info('x', ['order_id' => 5]);
    Log::channel('json')->getLogger()->close();

    expect(ingestedDocuments($history)[0])->toMatchArray(['message' => 'x', 'level_name' => 'INFO', 'context' => ['order_id' => 5]])
        ->and(ingestedDocuments($history)[0])->not->toHaveKey('_timestamp');
});

it('keeps the package formatter when the formatter option is default', function (): void {
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.plain' => ['driver' => 'openobserve', 'formatter' => 'default'],
    ]);

    expect(Log::channel('plain')->getLogger()->getHandlers()[0]->getFormatter())->toBeInstanceOf(OpenObserveFormatter::class);
});

it('applies a formatter set by a tap', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.tapped' => ['driver' => 'openobserve', 'tap' => [UseLineFormatter::class]],
    ]);

    Log::channel('tapped')->info('x');
    Log::channel('tapped')->getLogger()->close();

    expect(ingestedDocuments($history)[0]['message'])->toBe('x via tap');
});

it('pushes the configured processors onto the logger', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.processed' => [
            'driver' => 'openobserve',
            'processors' => [
                ProcessIdProcessor::class,
                ['processor' => TagProcessor::class, 'with' => ['tags' => ['checkout']]],
            ],
        ],
    ]);

    Log::channel('processed')->info('x');
    Log::channel('processed')->getLogger()->close();

    expect(ingestedDocuments($history)[0]['extra'])->toMatchArray(['process_id' => getmypid(), 'tags' => ['checkout']]);
});

it('runs handler processors on a batch', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    $handler = new OpenObserveHandler(app('openobserve-logger.client'), 'https://o2.example.test/api/default/default/_json', '', '', app(EmergencyReporter::class));
    $handler->pushProcessor(fn (LogRecord $record): LogRecord => $record->with(extra: ['processed' => true]));

    $handler->handleBatch([new LogRecord(new DateTimeImmutable(), 'test', Level::Info, 'x')]);

    expect(ingestedDocuments($history)[0]['extra'])->toBe(['processed' => true]);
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
