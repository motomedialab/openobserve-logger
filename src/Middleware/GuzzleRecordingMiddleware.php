<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Middleware;

use Closure;
use Throwable;
use GuzzleHttp\Promise\Create;
use Illuminate\Container\Container;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Exception\RequestException;
use Motomedialab\OpenObserveLogger\Support\Stopwatch;
use Motomedialab\OpenObserveLogger\Reporters\CaptureFailureReporter;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;

final readonly class GuzzleRecordingMiddleware
{
    public function __construct(private string $client, private ?OutboundRequestRecorder $recorder = null)
    {
        //
    }

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (! config('openobserve-logger.http.enabled')) {
                return $handler($request, $options);
            }

            try {
                $recorder = $this->recorder ?? Container::getInstance()->make(OutboundRequestRecorder::class);
            } catch (Throwable $throwable) {
                CaptureFailureReporter::report($throwable);

                return $handler($request, $options);
            }

            $start = Stopwatch::start();

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($recorder, $request, $start): ResponseInterface {
                    $recorder->record($this->client, $request, $response, Stopwatch::elapsedMs($start));

                    return $response;
                },
                function (mixed $reason) use ($recorder, $request, $start): PromiseInterface {
                    $response = $reason instanceof RequestException ? $reason->getResponse() : null;
                    $exception = $reason instanceof Throwable ? $reason : null;

                    $recorder->record($this->client, $request, $response, Stopwatch::elapsedMs($start), $exception);

                    return Create::rejectionFor($reason);
                },
            );
        };
    }
}
