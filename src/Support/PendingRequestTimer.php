<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Support;

use WeakMap;
use Psr\Http\Message\RequestInterface;

/**
 * Remembers when Laravel HTTP client requests started, so a failed connection can be timed.
 *
 * Laravel's ConnectionFailed event carries the request from Guzzle's exception, which is a different
 * object to the one in RequestSending when Guzzle middleware has changed it, so requests are also
 * matched by method and URL.
 */
final class PendingRequestTimer
{
    private const MAX_PENDING = 100;

    /**
     * @var WeakMap<RequestInterface, int>
     */
    private WeakMap $byRequest;

    /**
     * @var array<string, int>
     */
    private array $byMethodAndUrl = [];

    public function __construct()
    {
        $this->byRequest = new WeakMap();
    }

    public function start(RequestInterface $request): void
    {
        $start = Stopwatch::start();
        $key = $this->key($request);

        $this->byRequest[$request] = $start;

        unset($this->byMethodAndUrl[$key]);

        if (count($this->byMethodAndUrl) >= PendingRequestTimer::MAX_PENDING) {
            unset($this->byMethodAndUrl[array_key_first($this->byMethodAndUrl)]);
        }

        $this->byMethodAndUrl[$key] = $start;
    }

    public function elapsedMs(RequestInterface $request): ?float
    {
        $start = $this->byRequest[$request] ?? $this->byMethodAndUrl[$this->key($request)] ?? null;

        $this->forget($request);

        return $start === null ? null : Stopwatch::elapsedMs($start);
    }

    public function forget(RequestInterface $request): void
    {
        unset($this->byRequest[$request], $this->byMethodAndUrl[$this->key($request)]);
    }

    private function key(RequestInterface $request): string
    {
        return $request->getMethod() . ' ' . $request->getUri();
    }
}
