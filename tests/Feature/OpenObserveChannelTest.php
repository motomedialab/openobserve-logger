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
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use Monolog\Processor\TagProcessor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Cache\Events\CacheMissed;
use Monolog\Processor\ProcessIdProcessor;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Motomedialab\OpenObserveLogger\Support\BufferRegistry;
use Motomedialab\OpenObserveLogger\Handlers\OpenObserveHandler;
use Motomedialab\OpenObserveLogger\Reporters\EmergencyReporter;
use Motomedialab\OpenObserveLogger\Formatters\OpenObserveFormatter;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\LogToOpenObserve;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\UseLineFormatter;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;
use Motomedialab\OpenObserveLogger\Tests\Fixtures\MessageOnlyFormatter;

function bindOpenObserveClient(array $responses, array &$history): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    app()->instance('openobserve-logger.client', new Client(['handler' => $stack, 'http_errors' => false]));
}

function ingestedBody(array $history, int $index = 0): string
{
    $request = $history[$index]['request'];
    $body = (string) $request->getBody();

    return $request->getHeaderLine('Content-Encoding') === 'gzip' ? gzdecode($body) : $body;
}

function ingestedDocuments(array $history, int $index = 0): array
{
    return json_decode(ingestedBody($history, $index), true);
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

    $payload = ingestedDocuments($history);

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
        ->and(ingestedDocuments($history))->toHaveCount(1);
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
        ->and(array_column(ingestedDocuments($history), 'message'))->toBe(['before the job', 'inside the job']);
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
    ['OPENOBSERVE_COOLDOWN_STORE', 'redis', 'cooldown_store', 'redis'],
    ['OPENOBSERVE_COMPRESS', 'false', 'compress', false],
    ['OPENOBSERVE_MAX_BATCH_BYTES', '2048', 'max_batch_bytes', 2048],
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

it('shares the failure cooldown with the handlers of later requests', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500), new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    $errorLog = captureErrorLog(function () use (&$history): void {
        Log::channel('openobserve')->info('fails');
        Log::channel('openobserve')->getLogger()->close();

        Log::forgetChannel('openobserve');
        Log::channel('openobserve')->info('skipped by the next request');
        Log::channel('openobserve')->getLogger()->close();
        expect($history)->toHaveCount(1);

        $this->travel(31)->seconds();
        Log::forgetChannel('openobserve');
        Log::channel('openobserve')->info('sent');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($history)->toHaveCount(2)
        ->and(array_column(ingestedDocuments($history, 1), 'message'))->toBe(['sent'])
        ->and(substr_count($errorLog, 'OpenObserve ingest failed'))->toBe(1);
});

it('stores the failure cooldown in the configured cache store', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.cooldown_store' => 'second',
        'cache.stores.second' => ['driver' => 'array'],
    ]);

    captureErrorLog(function (): void {
        Log::channel('openobserve')->info('fails');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect(Cache::store('second')->has('openobserve-logger:paused:' . sha1('https://o2.example.test/api/default/default/_json')))->toBeTrue()
        ->and(Cache::has('openobserve-logger:paused:' . sha1('https://o2.example.test/api/default/default/_json')))->toBeFalse();
});

it('keeps the failure cooldown in the process when a channel uses the memory store', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500), new Response(200), new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.local' => ['driver' => 'openobserve', 'cooldown_store' => 'memory'],
    ]);

    captureErrorLog(function () use (&$history): void {
        Log::channel('local')->info('fails');
        Log::channel('local')->getLogger()->close();
        Log::channel('local')->info('skipped in this process');
        Log::channel('local')->getLogger()->close();
        expect($history)->toHaveCount(1);

        Log::forgetChannel('local');
        Log::channel('local')->info('sent by the next request');
        Log::channel('local')->getLogger()->close();
    });

    expect($history)->toHaveCount(2);
});

it('pauses in the process when the cache throws', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(500), new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);
    $cache = Double::for(Factory::class);
    $cache->allows('store')->throws(new RuntimeException('cache down'));
    app()->instance(Factory::class, $cache);
    app()->instance('cache', $cache);

    $errorLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('fails');
        expect(fn () => Log::channel('openobserve')->getLogger()->close())->not->toThrow(Throwable::class);
        Log::channel('openobserve')->info('skipped');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($history)->toHaveCount(1)
        ->and($errorLog)->toContain('OpenObserve ingest failed')
        ->and($errorLog)->not->toContain('cache down');
});

it('gzips the request body by default', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('x');
    Log::channel('openobserve')->getLogger()->close();

    expect($history[0]['request']->getHeaderLine('Content-Encoding'))->toBe('gzip')
        ->and(json_decode(gzdecode((string) $history[0]['request']->getBody()), true)[0]['message'])->toBe('x');
});

it('sends an uncompressed body when compression is off', function (array $config, string $channel): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test', 'logging.channels.plain' => ['driver' => 'openobserve'], ...$config]);

    Log::channel($channel)->info('x');
    Log::channel($channel)->getLogger()->close();

    expect($history[0]['request']->hasHeader('Content-Encoding'))->toBeFalse()
        ->and(json_decode((string) $history[0]['request']->getBody(), true)[0]['message'])->toBe('x');
})->with([
    'in the package config' => [['openobserve-logger.compress' => false], 'openobserve'],
    'on the channel' => [['logging.channels.plain' => ['driver' => 'openobserve', 'compress' => false]], 'plain'],
]);

it('ignores a content encoding set in the headers', function (bool $compress, array $expected): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'openobserve-logger.compress' => $compress,
        'openobserve-logger.headers' => ['content-encoding' => 'br'],
    ]);

    Log::channel('openobserve')->info('x');
    Log::channel('openobserve')->getLogger()->close();

    expect($history[0]['request']->getHeader('Content-Encoding'))->toBe($expected);
})->with([
    'compressed' => [true, ['gzip']],
    'uncompressed' => [false, []],
]);

function logMessagesToSmallBatches(array $channel, array $messages): void
{
    config([
        'openobserve-logger.url' => 'https://o2.example.test',
        'logging.channels.small' => ['driver' => 'openobserve', 'formatter' => MessageOnlyFormatter::class, 'buffer_limit' => 0, ...$channel],
    ]);

    foreach ($messages as $message) {
        Log::channel('small')->info($message);
    }

    Log::channel('small')->getLogger()->close();
}

it('splits a batch into requests that stay within the max batch bytes before compression', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200)], $history);

    logMessagesToSmallBatches(['max_batch_bytes' => 21], ['a', 'b', 'c']);

    expect($history)->toHaveCount(2)
        ->and($history[0]['request']->getHeaderLine('Content-Encoding'))->toBe('gzip')
        ->and(ingestedBody($history))->toBe('[{"m":"a"},{"m":"b"}]')
        ->and(ingestedBody($history, 1))->toBe('[{"m":"c"}]');
});

it('sends a record bigger than the max batch bytes on its own', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(200), new Response(200)], $history);

    logMessagesToSmallBatches(['max_batch_bytes' => 5], ['a', 'b', 'c']);

    expect($history)->toHaveCount(3)
        ->and(ingestedBody($history, 2))->toBe('[{"m":"c"}]');
});

it('sends the whole batch in one request with a max batch bytes of 0', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.max_batch_bytes' => 5]);

    logMessagesToSmallBatches(['max_batch_bytes' => 0], ['a', 'b', 'c']);

    expect($history)->toHaveCount(1)
        ->and(ingestedBody($history))->toBe('[{"m":"a"},{"m":"b"},{"m":"c"}]');
});

it('drops the rest of a batch when one of its requests fails', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200), new Response(500), new Response(200)], $history);

    $errorLog = captureErrorLog(fn () => logMessagesToSmallBatches(['max_batch_bytes' => 11], ['a', 'b', 'c']));

    expect($history)->toHaveCount(2)
        ->and(substr_count($errorLog, 'OpenObserve ingest failed'))->toBe(1);
});

it('reports the status, error header and start of the body of a failed ingest', function (): void {
    $history = [];
    $body = "Unauthorized\n   request\t" . str_repeat('x', 400);
    bindOpenObserveClient([new Response(401, ['X-Error-Message' => 'invalid credentials'], $body)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    $errorLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('x');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($errorLog)->toContain('OpenObserve ingest failed: HTTP 401')
        ->and($errorLog)->toContain('invalid credentials')
        ->and($errorLog)->toContain('Unauthorized request ' . str_repeat('x', 276))
        ->and($errorLog)->not->toContain(str_repeat('x', 277));
});

it('reports records that OpenObserve rejected without pausing', function (): void {
    $history = [];
    $partial = json_encode(['code' => 200, 'status' => [['name' => 'default', 'successful' => 47, 'failed' => 3, 'error' => 'bad field']]]);
    bindOpenObserveClient([new Response(200, [], $partial), new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    $errorLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('partly rejected');
        Log::channel('openobserve')->getLogger()->close();
        Log::channel('openobserve')->info('sent');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($history)->toHaveCount(2)
        ->and($errorLog)->toContain('OpenObserve rejected 3 of 50 records in stream default: bad field')
        ->and($errorLog)->not->toContain('OpenObserve ingest failed');
});

it('ignores a successful response body it does not recognise', function (string $body): void {
    $history = [];
    bindOpenObserveClient([new Response(200, [], $body)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    $errorLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('x');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($errorLog)->toBe('');
})->with([
    'not json' => 'ok',
    'a json list' => '[1,2]',
    'no status' => '{"code":200}',
    'a status string' => '{"status":"ok"}',
    'a failed count that is not a number' => '{"status":[{"name":"default","failed":"x"}]}',
    'no failures' => '{"code":200,"status":[{"name":"default","successful":1,"failed":0}]}',
]);

it('writes to the new emergency path when it changes', function (): void {
    $first = tempnam(sys_get_temp_dir(), 'o2');
    $second = tempnam(sys_get_temp_dir(), 'o2');

    try {
        config(['logging.channels.emergency.path' => $first]);
        app(EmergencyReporter::class)->report('first message');
        config(['logging.channels.emergency.path' => $second]);
        app(EmergencyReporter::class)->report('second message');

        expect(file_get_contents($first))->toContain('first message')->not->toContain('second message')
            ->and(file_get_contents($second))->toContain('second message');
    } finally {
        unlink($first);
        unlink($second);
    }
});

it('flushes every buffer through the public flush method', function (): void {
    $buffer = Double::for(BufferHandler::class);
    $buffer->expects('flush');
    app(BufferRegistry::class)->track($buffer);

    OpenObserveLogger::flush();
});

function trackedBuffers(BufferRegistry $registry): int
{
    return count((new ReflectionProperty($registry, 'handlers'))->getValue($registry));
}

it('flushes the buffers of the container handling the request, like an octane sandbox', function (): void {
    $sandbox = clone $this->app;
    $sandbox->instance(BufferRegistry::class, new BufferRegistry(resolve(EmergencyReporter::class)));
    $buffer = Double::for(BufferHandler::class);
    $buffer->expects('flush');
    $sandbox->make(BufferRegistry::class)->track($buffer);

    Container::setInstance($sandbox);

    try {
        $this->app->terminate();
    } finally {
        Container::setInstance($this->app);
    }
});

it('flushes buffers when octane finishes a request, task or tick', function (string $event): void {
    if (! class_exists('Laravel\Octane\Events\RequestTerminated')) {
        require_once __DIR__ . '/../Fixtures/OctaneEvents.php';
    }

    Event::forget($event);
    (new OpenObserveLoggerServiceProvider($this->app))->boot();
    $buffer = Double::for(BufferHandler::class);
    $buffer->expects('flush');
    resolve(BufferRegistry::class)->track($buffer);

    event(new $event());
})->with(['Laravel\Octane\Events\RequestTerminated', 'Laravel\Octane\Events\TaskTerminated', 'Laravel\Octane\Events\TickTerminated']);

it('lets go of the buffers of channels that are no longer used', function (): void {
    config(['openobserve-logger.url' => 'https://o2.example.test', 'logging.channels.unused' => ['driver' => 'openobserve']]);
    $registry = resolve(BufferRegistry::class);

    Log::build(['driver' => 'openobserve', 'stream' => 'first']);
    Log::build(['driver' => 'openobserve', 'stream' => 'second']);
    Log::channel('unused');
    Log::forgetChannel('unused');
    gc_collect_cycles();
    $registry->flush();

    expect(trackedBuffers($registry))->toBe(1);
});

it('still flushes the buffer of a channel the log manager holds', function (): void {
    $history = [];
    bindOpenObserveClient([new Response(200)], $history);
    config(['openobserve-logger.url' => 'https://o2.example.test']);

    Log::channel('openobserve')->info('x');
    gc_collect_cycles();
    resolve(BufferRegistry::class)->flush();

    expect($history)->toHaveCount(1);
});

it('does not resolve the queue manager when it boots', function (): void {
    expect($this->app->resolved('queue'))->toBeFalse();
});

it('does not read the package config again when the config is cached', function (): void {
    $cachedConfig = $this->app->getCachedConfigPath();
    file_put_contents($cachedConfig, '<?php return [];');
    $this->app->instance('config_loaded_from_cache', true);

    try {
        config(['openobserve-logger' => ['http' => ['enabled' => true]]]);

        (new OpenObserveLoggerServiceProvider($this->app))->register();

        expect(config('openobserve-logger.http'))->toBe(['enabled' => true]);
    } finally {
        unlink($cachedConfig);
    }
});

it('sends a batch once when reading the cooldown logs to the same channel', function (): void {
    $history = [];
    bindOpenObserveClient(array_fill(0, 5, new Response(200)), $history);
    config(['openobserve-logger.url' => 'https://o2.example.test', 'openobserve-logger.buffer_limit' => 2, 'openobserve-logger.compress' => false]);

    Event::listen(CacheMissed::class, function (): void {
        Log::channel('openobserve')->info('cache missed');
    });

    Log::channel('openobserve')->info('first');
    Log::channel('openobserve')->info('second');
    Log::channel('openobserve')->info('third');

    expect($history)->toHaveCount(1)
        ->and(array_column(ingestedDocuments($history), 'message'))->toBe(['first', 'second']);
});

function redirectingIngest(array &$history): HandlerStack
{
    $stack = HandlerStack::create(new MockHandler([new Response(302, ['Location' => 'https://login.example.test/']), new Response(200)]));
    $stack->push(Middleware::history($history));

    return $stack;
}

it('treats a redirect from the ingest endpoint as a failure', function (): void {
    $history = [];
    config(['openobserve-logger.url' => 'https://o2.example.test', 'openobserve-logger.guzzle' => ['handler' => redirectingIngest($history)]]);

    $emergencyLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('x');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($history)->toHaveCount(1)
        ->and($emergencyLog)->toContain('OpenObserve ingest failed: HTTP 302');
});

it('follows ingest redirects when the guzzle options allow them', function (): void {
    $history = [];
    config(['openobserve-logger.url' => 'https://o2.example.test', 'openobserve-logger.guzzle' => ['handler' => redirectingIngest($history), 'allow_redirects' => true]]);

    $emergencyLog = captureErrorLog(function (): void {
        Log::channel('openobserve')->info('x');
        Log::channel('openobserve')->getLogger()->close();
    });

    expect($history)->toHaveCount(2)
        ->and($emergencyLog)->toBe('');
});
