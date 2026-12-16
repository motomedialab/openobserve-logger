<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger;

use Closure;
use ReflectionMethod;
use ReflectionProperty;
use Stripe\ApiRequestor;
use GuzzleHttp\HandlerStack;
use Stripe\HttpClient\CurlClient;
use Psr\Http\Message\RequestInterface;
use Stripe\HttpClient\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Motomedialab\OpenObserveLogger\Support\BufferRegistry;
use Motomedialab\OpenObserveLogger\Clients\RecordingStripeClient;
use Motomedialab\OpenObserveLogger\Reporters\CaptureFailureReporter;
use Motomedialab\OpenObserveLogger\Middleware\GuzzleRecordingMiddleware;

final class OpenObserveLogger
{
    private static ?Closure $httpRecordFilter = null;

    private static ?Closure $httpRecordTap = null;

    /**
     * Decides whether an outbound call is recorded, after the config filters. Return false to skip the call.
     *
     * @param  (Closure(RequestInterface, ?ResponseInterface, string): bool)|null  $filter
     */
    public static function recordHttpUsing(?Closure $filter): void
    {
        OpenObserveLogger::$httpRecordFilter = $filter;
    }

    /**
     * Changes the redacted record of an outbound call before it is logged. Return the array to log.
     *
     * @param  (Closure(array<string, mixed>, RequestInterface, ?ResponseInterface): array<string, mixed>)|null  $callback
     */
    public static function tapHttpRecordUsing(?Closure $callback): void
    {
        OpenObserveLogger::$httpRecordTap = $callback;
    }

    /**
     * @internal
     */
    public static function httpRecordFilter(): ?Closure
    {
        return OpenObserveLogger::$httpRecordFilter;
    }

    /**
     * @internal
     */
    public static function httpRecordTap(): ?Closure
    {
        return OpenObserveLogger::$httpRecordTap;
    }

    /**
     * Removes the hooks set by recordHttpUsing() and tapHttpRecordUsing(), and forgets which capture failures have
     * been reported. They are static, so call this in your tests' tearDown() to stop them leaking into other tests.
     */
    public static function flushState(): void
    {
        OpenObserveLogger::$httpRecordFilter = null;
        OpenObserveLogger::$httpRecordTap = null;

        CaptureFailureReporter::flushState();
    }

    public static function flush(): void
    {
        resolve(BufferRegistry::class)->flush();
    }

    public static function guzzleMiddleware(string $client): GuzzleRecordingMiddleware
    {
        return new GuzzleRecordingMiddleware($client);
    }

    public static function guzzleHandlerStack(string $client): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(OpenObserveLogger::guzzleMiddleware($client), 'openobserve-logger');

        return $stack;
    }

    public static function captureStripe(string $client = 'stripe'): void
    {
        if (! config('openobserve-logger.http.enabled') || ! class_exists(ApiRequestor::class)) {
            return;
        }

        $current = OpenObserveLogger::currentStripeClient();

        ApiRequestor::setHttpClient($current instanceof RecordingStripeClient
            ? $current->named($client)
            : new RecordingStripeClient($current, client: $client));
    }

    /**
     * Stripe made `ApiRequestor::httpClient()` public and static in v17. Older versions keep it private,
     * so the configured client is read from the static property, falling back to Stripe's own default.
     */
    private static function currentStripeClient(): ClientInterface
    {
        $accessor = new ReflectionMethod(ApiRequestor::class, 'httpClient');

        if ($accessor->isPublic() && $accessor->isStatic()) {
            return ApiRequestor::httpClient();
        }

        $configured = (new ReflectionProperty(ApiRequestor::class, '_httpClient'))->getValue();

        return $configured instanceof ClientInterface ? $configured : CurlClient::instance();
    }
}
