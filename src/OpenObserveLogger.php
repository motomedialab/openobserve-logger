<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger;

use ReflectionMethod;
use ReflectionProperty;
use Stripe\ApiRequestor;
use GuzzleHttp\HandlerStack;
use Stripe\HttpClient\CurlClient;
use Stripe\HttpClient\ClientInterface;
use Motomedialab\OpenObserveLogger\Http\RecordingStripeClient;
use Motomedialab\OpenObserveLogger\Http\OutboundRequestRecorder;
use Motomedialab\OpenObserveLogger\Http\GuzzleRecordingMiddleware;

final class OpenObserveLogger
{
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

    public static function captureStripe(): void
    {
        if (! config('openobserve-logger.http.enabled') || ! class_exists(ApiRequestor::class)) {
            return;
        }

        $current = OpenObserveLogger::currentStripeClient();

        if ($current instanceof RecordingStripeClient) {
            return;
        }

        ApiRequestor::setHttpClient(new RecordingStripeClient($current, resolve(OutboundRequestRecorder::class)));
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
