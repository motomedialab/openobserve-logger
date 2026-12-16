<?php

declare(strict_types=1);

use Monolog\Level;
use Monolog\Logger;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Motomedialab\OpenObserveLogger\Services\Redactor;
use Motomedialab\OpenObserveLogger\Services\BodyReader;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;
use Motomedialab\OpenObserveLogger\Middleware\GuzzleRecordingMiddleware;

beforeEach(function (): void {
    config(['openobserve-logger.http.enabled' => true]);

    $this->testHandler = new TestHandler();
    $this->recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$this->testHandler]));
    $this->mock = new MockHandler();
    $this->client = function () {
        $stack = HandlerStack::create($this->mock);
        $stack->push(new GuzzleRecordingMiddleware('example-sdk', $this->recorder), 'openobserve-logger');

        return new Client(['handler' => $stack]);
    };
});

it('records fulfilled guzzle requests', function (): void {
    $this->mock->append(new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'));

    $response = ($this->client)()->get('https://api.example.test/things');
    $record = $this->testHandler->getRecords()[0];

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('{"ok":true}')
        ->and($record->context['client'])->toBe('example-sdk')
        ->and($record->context['response']['status'])->toBe(200)
        ->and($record->context['duration_ms'])->toBeGreaterThan(0);
});

it('records rejected guzzle requests and rethrows', function (): void {
    $this->mock->append(new ConnectException('refused', new Request('GET', 'https://api.example.test/things')));

    expect(fn () => ($this->client)()->get('https://api.example.test/things'))->toThrow(ConnectException::class);

    $record = $this->testHandler->getRecords()[0];

    expect($record->context['outcome'])->toBe('connection_failed')
        ->and($record->context['error'])->toBe('refused');
});

it('redacts secrets in rejected guzzle request messages', function (): void {
    $url = 'https://www.google-analytics.com/mp/collect?api_secret=abc&x=1';
    $this->mock->append(new ConnectException("cURL error 7: refused for $url", new Request('GET', $url)));

    expect(fn () => ($this->client)()->get($url))->toThrow(ConnectException::class);

    $error = $this->testHandler->getRecords()[0]->context['error'];

    expect($error)->toContain('api_secret=%5BREDACTED%5D&x=1')
        ->and($error)->not->toContain('abc');
});

it('records http errors from guzzle', function (): void {
    $this->mock->append(new Response(503, [], 'down'));

    expect(fn () => ($this->client)()->get('https://api.example.test/things'))->toThrow(RequestException::class);

    $record = $this->testHandler->getRecords()[0];

    expect($record->level)->toBe(Level::Error)
        ->and($record->context['outcome'])->toBe('http_error')
        ->and($record->context['response']['status'])->toBe(503);
});

it('leaves a binary request stream intact', function (): void {
    $this->mock->append(new Response(200));
    $resource = fopen('php://temp', 'r+');
    fwrite($resource, 'binary-payload');
    rewind($resource);

    ($this->client)()->put('https://api.example.test/upload', ['body' => Utils::streamFor($resource), 'headers' => ['Content-Type' => 'application/octet-stream']]);

    expect($this->testHandler->getRecords()[0]->context['request']['body'])->toBe('[binary application/octet-stream]')
        ->and((string) $this->mock->getLastRequest()->getBody())->toBe('binary-payload');
});

it('passes guzzle requests straight through when capture is disabled', function (): void {
    config(['openobserve-logger.http.enabled' => false]);
    $this->mock->append(new Response(200, [], 'plain'));

    $response = ($this->client)()->get('https://api.example.test/things');

    expect((string) $response->getBody())->toBe('plain')
        ->and($this->testHandler->getRecords())->toBeEmpty();
});

it('builds a handler stack with the middleware pushed', function (): void {
    expect((string) OpenObserveLogger::guzzleHandlerStack('example-sdk'))->toContain('openobserve-logger')
        ->and(OpenObserveLogger::guzzleMiddleware('example-sdk'))->toBeInstanceOf(GuzzleRecordingMiddleware::class);
});

it('does not resolve the recorder when capture is disabled', function (): void {
    config(['openobserve-logger.http.enabled' => false]);
    $this->mock->append(new Response(200));
    $stack = HandlerStack::create($this->mock);
    $stack->push(OpenObserveLogger::guzzleMiddleware('example-sdk'));

    (new Client(['handler' => $stack]))->get('https://api.example.test/things');

    expect(app()->resolved(OutboundRequestRecorder::class))->toBeFalse();
});

it('resolves the recorder lazily when capture is enabled', function (): void {
    app()->instance(OutboundRequestRecorder::class, $this->recorder);
    $this->mock->append(new Response(200));
    $stack = HandlerStack::create($this->mock);
    $stack->push(OpenObserveLogger::guzzleMiddleware('example-sdk'));

    (new Client(['handler' => $stack]))->get('https://api.example.test/things');

    expect($this->testHandler->getRecords())->toHaveCount(1)
        ->and($this->testHandler->getRecords()[0]->context['client'])->toBe('example-sdk');
});

it('reports a recorder that cannot be built and still sends the request', function (): void {
    app()->bind(OutboundRequestRecorder::class, fn () => throw new RuntimeException('recorder broke'));
    $this->mock->append(new Response(200, [], 'plain'));
    $stack = HandlerStack::create($this->mock);
    $stack->push(OpenObserveLogger::guzzleMiddleware('example-sdk'));

    $emergencyLog = captureErrorLog(function () use ($stack): void {
        expect((string) (new Client(['handler' => $stack]))->get('https://api.example.test/things')->getBody())->toBe('plain');
    });

    expect($emergencyLog)->toContain('OpenObserve HTTP capture failed: recorder broke');
});

it('records guzzle calls when laravel client capture is off', function (): void {
    config(['openobserve-logger.http.capture_laravel_client' => false]);
    $this->mock->append(new Response(200));

    ($this->client)()->get('https://api.example.test/things');

    expect($this->testHandler->getRecords())->toHaveCount(1);
});
