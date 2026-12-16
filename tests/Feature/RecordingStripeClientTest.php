<?php

declare(strict_types=1);

use Monolog\Logger;
use JMac\Testing\Double;
use Stripe\ApiRequestor;
use Monolog\Handler\TestHandler;
use Illuminate\Support\Facades\Log;
use Stripe\Util\CaseInsensitiveArray;
use Stripe\HttpClient\ClientInterface;
use Stripe\Exception\ApiConnectionException;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Motomedialab\OpenObserveLogger\Services\Redactor;
use Motomedialab\OpenObserveLogger\Services\BodyReader;
use Motomedialab\OpenObserveLogger\Clients\RecordingStripeClient;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;

beforeEach(function (): void {
    config(['openobserve-logger.http.enabled' => true]);

    $this->testHandler = new TestHandler();
    $this->recorder = new OutboundRequestRecorder(resolve(Redactor::class), resolve(BodyReader::class), new Logger('outbound', [$this->testHandler]));
});

afterEach(function (): void {
    ApiRequestor::setHttpClient(null);
});

function configuredStripeClient(): mixed
{
    return (new ReflectionProperty(ApiRequestor::class, '_httpClient'))->getValue();
}

it('records stripe requests with the secret key redacted', function (): void {
    $result = ['{"id":"re_1"}', 200, new CaseInsensitiveArray(['Content-Type' => 'application/json'])];
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns($result);

    $returned = (new RecordingStripeClient($inner, $this->recorder))->request(
        'post',
        'https://api.stripe.test/v1/refunds',
        ['Authorization: Bearer sk_live_secret', 'Content-Type: application/x-www-form-urlencoded'],
        ['amount' => 500, 'charge' => 'ch_1'],
        false,
    );

    $record = $this->testHandler->getRecords()[0];

    expect($returned)->toBe($result)
        ->and($record->context['client'])->toBe('stripe')
        ->and($record->context['request']['headers']['Authorization'])->toBe(['[REDACTED]'])
        ->and($record->context['request']['body'])->toContain('amount=500')
        ->and($record->context['response']['status'])->toBe(200)
        ->and($record->context['response']['headers']['content-type'])->toBe(['application/json']);
});

it('appends params as the query for get requests', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);

    (new RecordingStripeClient($inner, $this->recorder))->request('get', 'https://api.stripe.test/v1/charges', [], ['limit' => 3], false);

    expect($this->testHandler->getRecords()[0]->context['request']['url'])->toContain('limit=3');
});

it('records stripe connection failures and rethrows', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->throws(new ApiConnectionException('no route'));

    expect(fn () => (new RecordingStripeClient($inner, $this->recorder))->request('post', 'https://api.stripe.test/v1/refunds', [], ['amount' => 1], false))
        ->toThrow(ApiConnectionException::class);

    $record = $this->testHandler->getRecords()[0];

    expect($record->context['outcome'])->toBe('connection_failed')
        ->and($record->context['error'])->toBe('no route');
});

it('records a placeholder for file uploads', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);

    (new RecordingStripeClient($inner, $this->recorder))->request('post', 'https://files.stripe.test/v1/files', [], ['file' => new CURLFile(__FILE__)], true);

    expect($this->testHandler->getRecords()[0]->context['request']['body'])->toBe('[multipart upload]');
});

it('does not wire stripe when capture is disabled', function (): void {
    config(['openobserve-logger.http.enabled' => false]);

    OpenObserveLogger::captureStripe();

    expect(configuredStripeClient())->not->toBeInstanceOf(RecordingStripeClient::class);
});

it('wires stripe when capture is enabled', function (): void {
    OpenObserveLogger::captureStripe();

    expect(configuredStripeClient())->toBeInstanceOf(RecordingStripeClient::class);
});

it('still calls the inner client when a header cannot be recorded', function (): void {
    $result = ['{}', 200, new CaseInsensitiveArray()];
    $inner = Double::for(ClientInterface::class);
    $inner->expects('request')->returns($result);

    $returned = (new RecordingStripeClient($inner, $this->recorder))->request('post', 'https://api.stripe.test/v1/refunds', ["X-Bad: line\nbreak"], ['amount' => 1], false);

    expect($returned)->toBe($result);
});

it('returns a result with an unrecordable status', function (): void {
    $result = ['', 0, new CaseInsensitiveArray()];
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns($result);

    expect((new RecordingStripeClient($inner, $this->recorder))->request('get', 'https://api.stripe.test/v1/charges', [], [], false))->toBe($result);
});

it('does not wrap the stripe client twice', function (): void {
    OpenObserveLogger::captureStripe();
    $first = configuredStripeClient();

    OpenObserveLogger::captureStripe();

    expect(configuredStripeClient())->toBe($first);
});

it('wraps the currently configured stripe client', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);
    ApiRequestor::setHttpClient($inner);

    OpenObserveLogger::captureStripe();

    expect(configuredStripeClient())->toBeInstanceOf(RecordingStripeClient::class);
});

it('records stripe v2 request bodies as json, like the sdk sends them', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);

    (new RecordingStripeClient($inner, $this->recorder))->request(
        'post',
        'https://api.stripe.test/v2/core/events',
        ['Authorization: Bearer sk_live_secret'],
        ['name' => 'evt', 'nested' => ['client_secret' => 'cs_1', 'list' => [1, 2]]],
        false,
        'v2',
    );

    $request = $this->testHandler->getRecords()[0]->context['request'];

    expect($request['headers']['Content-Type'])->toBe(['application/json'])
        ->and(json_decode($request['body'], true))->toBe(['name' => 'evt', 'nested' => ['client_secret' => '[REDACTED]', 'list' => [1, 2]]]);
});

it('records an empty body for stripe v2 requests without params', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);

    (new RecordingStripeClient($inner, $this->recorder))->request('post', 'https://api.stripe.test/v2/core/events', ['Content-Type: application/json'], [], false, 'v2');

    $request = $this->testHandler->getRecords()[0]->context['request'];

    expect($request['body'])->toBeNull()
        ->and($request['body_bytes'])->toBe(0);
});

it('records stripe calls under a custom client name', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);
    ApiRequestor::setHttpClient($inner);
    app()->instance(OutboundRequestRecorder::class, $this->recorder);

    OpenObserveLogger::captureStripe('stripe-connect');
    configuredStripeClient()->request('get', 'https://api.stripe.test/v1/charges', [], [], false);

    expect($this->testHandler->getRecords()[0]->context['client'])->toBe('stripe-connect');
});

it('reports a stripe call that cannot be recorded to the emergency log', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);

    $emergencyLog = captureErrorLog(fn () => (new RecordingStripeClient($inner, $this->recorder))->request('post', 'https://api.stripe.test/v1/refunds', ["X-Bad: line\nbreak"], [], false));

    expect($emergencyLog)->toContain('OpenObserve HTTP capture failed:');
});

it('records to the log channel of the current app after the app is refreshed', function (): void {
    $inner = Double::for(ClientInterface::class);
    $inner->allows('request')->returns(['{}', 200, new CaseInsensitiveArray()]);
    ApiRequestor::setHttpClient($inner);
    $useTestChannel = function (): TestHandler {
        config(['openobserve-logger.http.channel' => 'outbound', 'logging.channels.outbound' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

        return Log::channel('outbound')->getLogger()->getHandlers()[0];
    };
    $oldHandler = $useTestChannel();
    OpenObserveLogger::captureStripe();

    $this->refreshApplication();
    $newHandler = $useTestChannel();
    configuredStripeClient()->request('get', 'https://api.stripe.test/v1/charges', [], [], false);

    expect($oldHandler->getRecords())->toBeEmpty()
        ->and($newHandler->getRecords())->toHaveCount(1);
});
