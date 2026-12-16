<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Clients;

use Throwable;
use Stripe\Util\Util;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Psr\Http\Message\RequestInterface;
use Stripe\HttpClient\ClientInterface;
use Stripe\Exception\ApiConnectionException;
use Motomedialab\OpenObserveLogger\Support\Stopwatch;
use Motomedialab\OpenObserveLogger\Reporters\CaptureFailureReporter;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;

final readonly class RecordingStripeClient implements ClientInterface
{
    /**
     * Stripe keeps this client in a static property, so it can outlive the application that wired it. Without a
     * recorder, one is resolved from the current container for every call.
     */
    public function __construct(private ClientInterface $inner, private ?OutboundRequestRecorder $recorder = null, private string $client = 'stripe')
    {
        //
    }

    public function named(string $client): RecordingStripeClient
    {
        return $client === $this->client ? $this : new RecordingStripeClient($this->inner, $this->recorder, $client);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserAgentInfo(): array
    {
        return method_exists($this->inner, 'getUserAgentInfo') ? $this->inner->getUserAgentInfo() : [];
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, mixed>  $params
     * @return array<int, mixed>
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $start = Stopwatch::start();

        try {
            $result = $this->inner->request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
        } catch (ApiConnectionException $exception) {
            $this->record($method, $absUrl, $headers, $params, $hasFile, $apiMode, null, Stopwatch::elapsedMs($start), $exception);

            throw $exception;
        }

        $this->record($method, $absUrl, $headers, $params, $hasFile, $apiMode, $result, Stopwatch::elapsedMs($start));

        return $result;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, mixed>  $params
     * @param  array<int, mixed>|null  $result
     */
    private function record(mixed $method, mixed $absUrl, mixed $headers, mixed $params, mixed $hasFile, mixed $apiMode, ?array $result, float $durationMs, ?Throwable $exception = null): void
    {
        try {
            $request = $this->psrRequest((string) $method, (string) $absUrl, (array) $headers, (array) $params, (bool) $hasFile, (string) $apiMode);
            $response = $result === null ? null : new Response((int) $result[1], $this->plainHeaders($result[2]), (string) $result[0]);

            ($this->recorder ?? Container::getInstance()->make(OutboundRequestRecorder::class))->record($this->client, $request, $response, $durationMs, $exception);
        } catch (Throwable $throwable) {
            CaptureFailureReporter::report($throwable);
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, mixed>  $params
     */
    private function psrRequest(string $method, string $absUrl, array $headers, array $params, bool $hasFile, string $apiMode): RequestInterface
    {
        $method = strtoupper($method);
        $isQuery = in_array($method, ['GET', 'DELETE'], true);

        if (! $isQuery && ! $hasFile && $apiMode === 'v2') {
            return new Request($method, $absUrl, ['Content-Type' => 'application/json'] + $this->splitHeaders($headers, except: 'content-type'), $this->jsonBody($params));
        }

        $encoded = $hasFile ? '[multipart upload]' : Util::encodeParameters(Util::objectsToIds($params), $apiMode);

        if ($isQuery && $encoded !== '' && ! $hasFile) {
            return new Request($method, $absUrl . (str_contains($absUrl, '?') ? '&' : '?') . $encoded, $this->splitHeaders($headers));
        }

        return new Request($method, $absUrl, $this->splitHeaders($headers), $isQuery ? null : $encoded);
    }

    /**
     * Mirrors Stripe's CurlClient, which JSON-encodes v2 bodies and sends no body at all when there are no params.
     *
     * @param  array<string, mixed>  $params
     */
    private function jsonBody(array $params): ?string
    {
        $params = Util::objectsToIds($params);

        if ($params === []) {
            return null;
        }

        $encoded = json_encode($params);

        return $encoded === false ? null : $encoded;
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    private function splitHeaders(array $headers, ?string $except = null): array
    {
        $split = [];

        foreach ($headers as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');

            if ($except !== null && strtolower(trim($name)) === $except) {
                continue;
            }

            $split[trim($name)] = trim($value);
        }

        return $split;
    }

    /**
     * @param  iterable<string, mixed>  $headers
     * @return array<string, string>
     */
    private function plainHeaders(iterable $headers): array
    {
        return array_map(strval(...), is_array($headers) ? $headers : iterator_to_array($headers));
    }
}
