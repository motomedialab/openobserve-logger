<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Services;

use Closure;
use Throwable;
use Psr\Log\LogLevel;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;
use Illuminate\Log\LogManager;
use Illuminate\Container\Container;
use Psr\Http\Message\StreamInterface;
use Illuminate\Contracts\Auth\Factory;
use Psr\Http\Message\RequestInterface;
use Illuminate\Support\Facades\Context;
use Psr\Http\Message\ResponseInterface;
use Motomedialab\OpenObserveLogger\Enums\Outcome;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Motomedialab\OpenObserveLogger\Support\JobOriginStack;
use Motomedialab\OpenObserveLogger\Reporters\CaptureFailureReporter;

final readonly class OutboundRequestRecorder
{
    public function __construct(
        private Redactor $redactor,
        private BodyReader $bodyReader,
        private ?LoggerInterface $logger = null,
    ) {
        //
    }

    public function record(string $client, RequestInterface $request, ?ResponseInterface $response, ?float $durationMs, ?Throwable $exception = null): void
    {
        if (! config('openobserve-logger.http.enabled')) {
            return;
        }

        try {
            $client = $this->clientName($client, $request);

            if (! $this->shouldRecord($client, $request, $response)) {
                return;
            }

            $uri = $request->getUri();
            $message = sprintf('%s %s%s %s', $request->getMethod(), $uri->getHost(), $uri->getPath(), $response?->getStatusCode() ?? 'failed');

            $this->logger()->log($this->level($response), $message, $this->tap([
                'client' => $client,
                'outcome' => $this->outcome($response)->value,
                'trace_id' => $this->traceId(),
                'origin' => $this->origin(),
                'user_id' => $this->userId(),
                'duration_ms' => $durationMs,
                'request' => $this->requestContext($request),
                'response' => $response instanceof ResponseInterface ? $this->responseContext($response) : null,
                'error' => $exception instanceof Throwable ? $this->redactor->message($exception->getMessage()) : null,
            ], $request, $response));
        } catch (Throwable $throwable) {
            CaptureFailureReporter::report($throwable);
        }
    }

    /**
     * Resolved for each record from the current container, so a recorder never writes to the logger of an
     * application that has since been replaced, such as a previous Octane request or test.
     */
    private function logger(): LoggerInterface
    {
        return $this->logger ?? Container::getInstance()->make(LogManager::class)->channel(config('openobserve-logger.http.channel'));
    }

    private function clientName(string $client, RequestInterface $request): string
    {
        if ($client !== 'laravel-http') {
            return $client;
        }

        $host = $request->getUri()->getHost();

        foreach ((array) config('openobserve-logger.http.clients', []) as $pattern => $name) {
            if (Str::is((string) $pattern, $host, true)) {
                return (string) $name;
            }
        }

        return $client;
    }

    private function shouldRecord(string $client, RequestInterface $request, ?ResponseInterface $response): bool
    {
        $host = $request->getUri()->getHost();
        $onlyHosts = (array) config('openobserve-logger.http.only_hosts', []);

        if ($onlyHosts !== [] && ! Str::is($onlyHosts, $host, true)) {
            return false;
        }

        if (Str::is((array) config('openobserve-logger.http.ignore_hosts', []), $host, true)) {
            return false;
        }

        if (Str::is((array) config('openobserve-logger.http.ignore_urls', []), $host . $request->getUri()->getPath(), true)) {
            return false;
        }

        $filter = OpenObserveLogger::httpRecordFilter();

        return ! $filter instanceof Closure || $filter($request, $response, $client) !== false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function tap(array $context, RequestInterface $request, ?ResponseInterface $response): array
    {
        $tap = OpenObserveLogger::httpRecordTap();

        if (! $tap instanceof Closure) {
            return $context;
        }

        $tapped = $tap($context, $request, $response);

        if (! is_array($tapped)) {
            throw new UnexpectedValueException('tapHttpRecordUsing must return an array, got ' . get_debug_type($tapped));
        }

        return $tapped;
    }

    private function userId(): int|string|null
    {
        try {
            $container = Container::getInstance();

            if (! $container->bound('auth')) {
                return null;
            }

            $auth = $container->make(Factory::class)->guard();

            return $auth->hasUser() ? $auth->id() : null;
        } catch (Throwable $throwable) {
            CaptureFailureReporter::report($throwable);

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
        $job = JobOriginStack::current();

        if ($job !== null) {
            return ['type' => 'job', 'name' => $job];
        }

        if (app()->runningInConsole()) {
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
        $body = $this->body($request->getBody(), $request->getHeaderLine('Content-Type'), $request->getHeaderLine('Content-Encoding'));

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
        $body = $this->body($response->getBody(), $response->getHeaderLine('Content-Type'), $response->getHeaderLine('Content-Encoding'));

        return [
            'status' => $response->getStatusCode(),
            'headers' => $this->redactor->headers($response->getHeaders()),
            'body' => $body['body'],
            'body_bytes' => $body['bytes'],
        ];
    }

    /**
     * @return array{body: ?string, bytes: ?int}
     */
    private function body(StreamInterface $body, string $contentType, string $contentEncoding): array
    {
        if (! config('openobserve-logger.http.record_bodies', true)) {
            return ['body' => null, 'bytes' => $body->getSize()];
        }

        return $this->bodyReader->read($body, $contentType, $contentEncoding);
    }
}
