<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger;

use Stripe\ApiRequestor;
use GuzzleHttp\HandlerStack;
use Motomedialab\OpenObserveLogger\Http\RecordingStripeClient;
use Motomedialab\OpenObserveLogger\Http\OutboundRequestRecorder;
use Motomedialab\OpenObserveLogger\Http\GuzzleRecordingMiddleware;

final class OpenObserveLogger
{
    public static function guzzleMiddleware(string $client): GuzzleRecordingMiddleware
    {
        return new GuzzleRecordingMiddleware(resolve(OutboundRequestRecorder::class), $client);
    }

    public static function guzzleHandlerStack(string $client): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(self::guzzleMiddleware($client), 'openobserve-logger');

        return $stack;
    }

    public static function captureStripe(): void
    {
        if (! config('openobserve-logger.http.enabled') || ! class_exists(ApiRequestor::class)) {
            return;
        }

        $current = ApiRequestor::httpClient();

        if ($current instanceof RecordingStripeClient) {
            return;
        }

        ApiRequestor::setHttpClient(new RecordingStripeClient($current, resolve(OutboundRequestRecorder::class)));
    }
}
