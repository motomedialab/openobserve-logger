<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

use Throwable;
use Psr\Log\LogLevel;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Illuminate\Contracts\Auth\Factory;
use Psr\Http\Message\RequestInterface;
use Illuminate\Support\Facades\Context;
use Psr\Http\Message\ResponseInterface;
use Illuminate\Contracts\Foundation\Application;

final readonly class OutboundRequestRecorder
{
    public function __construct(
        private Redactor $redactor,
        private BodyReader $bodyReader,
        private LoggerInterface $logger,
        private Application $app,
    ) {
        //
    }

    public function record(string $client, RequestInterface $request, ?ResponseInterface $response, ?float $durationMs, ?Throwable $exception = null): void
    {
        if (! config('openobserve-logger.http.enabled')) {
            return;
        }

        try {
            $uri = $request->getUri();
            $message = sprintf('%s %s%s %s', $request->getMethod(), $uri->getHost(), $uri->getPath(), $response?->getStatusCode() ?? 'failed');

            $this->logger->log($this->level($response), $message, [
                'client' => $client,
                'app' => config('app.name'),
                'outcome' => $this->outcome($response)->value,
                'trace_id' => $this->traceId(),
                'origin' => $this->origin(),
                'user_id' => $this->userId(),
                'environment' => config('app.env'),
                'hostname' => gethostname(),
                'duration_ms' => $durationMs,
                'request' => $this->requestContext($request),
                'response' => $response instanceof ResponseInterface ? $this->responseContext($response) : null,
                'error' => $exception instanceof Throwable ? $this->redactor->message($exception->getMessage()) : null,
            ]);
        } catch (Throwable) {
            return;
        }
    }

    private function userId(): int|string|null
    {
        try {
            if (! $this->app->bound('auth')) {
                return null;
            }

            $auth = $this->app->make(Factory::class)->guard();

            return $auth->hasUser() ? $auth->id() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function level(?ResponseInterface $response): string
    {
        $status = $response?->getStatusCode();

        return match (true) {
            $status === null, $status >= 500 => LogLevel::ERROR,
            $status >= 400 => LogLevel::WARNING,
            default => LogLevel::INFO,
        };
    }

    private function outcome(?ResponseInterface $response): Outcome
    {
        return match (true) {
            ! $response instanceof ResponseInterface => Outcome::ConnectionFailed,
            $response->getStatusCode() >= 400 => Outcome::HttpError,
            default => Outcome::Success,
        };
    }

    private function traceId(): string
    {
        $traceId = Context::getHidden('openobserve_trace_id');

        if (! is_string($traceId)) {
            $traceId = (string) Str::uuid();
            Context::addHidden('openobserve_trace_id', $traceId);
        }

        return $traceId;
    }

    /**
     * @return array{type: 'http'|'job'|'console', name: string}
     */
    private function origin(): array
    {
        $job = Context::getHidden('openobserve_job');

        if (is_string($job)) {
            return ['type' => 'job', 'name' => $job];
        }

        if ($this->app->runningInConsole()) {
            return ['type' => 'console', 'name' => (string) ($_SERVER['argv'][1] ?? 'unknown')];
        }

        $request = request();

        return ['type' => 'http', 'name' => $request->route()?->getName() ?? $request->method() . ' /' . ltrim($request->path(), '/')];
    }

    /**
     * @return array{method: string, url: string, host: string, path: string, headers: array<string, array<string>>, body: ?string, body_bytes: ?int}
     */
    private function requestContext(RequestInterface $request): array
    {
        $body = $this->bodyReader->read($request->getBody(), $request->getHeaderLine('Content-Type'));

        return [
            'method' => $request->getMethod(),
            'url' => $this->redactor->uri($request->getUri()),
            'host' => $request->getUri()->getHost(),
            'path' => $request->getUri()->getPath(),
            'headers' => $this->redactor->headers($request->getHeaders()),
            'body' => $body['body'],
            'body_bytes' => $body['bytes'],
        ];
    }

    /**
     * @return array{status: int, headers: array<string, array<string>>, body: ?string, body_bytes: ?int}
     */
    private function responseContext(ResponseInterface $response): array
    {
        $body = $this->bodyReader->read($response->getBody(), $response->getHeaderLine('Content-Type'));

        return [
            'status' => $response->getStatusCode(),
            'headers' => $this->redactor->headers($response->getHeaders()),
            'body' => $body['body'],
            'body_bytes' => $body['bytes'],
        ];
    }
}
