<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

use Closure;
use Throwable;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Exception\RequestException;

final readonly class GuzzleRecordingMiddleware
{
    public function __construct(private OutboundRequestRecorder $recorder, private string $client)
    {
    }

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (! config('openobserve-logger.http.enabled')) {
                return $handler($request, $options);
            }

            $start = hrtime(true);

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($request, $start): ResponseInterface {
                    $this->recorder->record($this->client, $request, $response, $this->elapsed($start));

                    return $response;
                },
                function (mixed $reason) use ($request, $start): PromiseInterface {
                    $response = $reason instanceof RequestException ? $reason->getResponse() : null;
                    $exception = $reason instanceof Throwable ? $reason : null;

                    $this->recorder->record($this->client, $request, $response, $this->elapsed($start), $exception);

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    private function elapsed(int|float $start): float
    {
        return round((hrtime(true) - $start) / 1_000_000, 2);
    }
}
