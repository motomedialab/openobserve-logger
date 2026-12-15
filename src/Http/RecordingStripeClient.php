<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

use Throwable;
use Stripe\Util\Util;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Stripe\HttpClient\ClientInterface;
use Stripe\Exception\ApiConnectionException;

final readonly class RecordingStripeClient implements ClientInterface
{
    public function __construct(private ClientInterface $inner, private OutboundRequestRecorder $recorder)
    {
        //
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

            $this->recorder->record('stripe', $request, $response, $durationMs, $exception);
        } catch (Throwable) {
            return;
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, mixed>  $params
     */
    private function psrRequest(string $method, string $absUrl, array $headers, array $params, bool $hasFile, string $apiMode): RequestInterface
    {
        $method = strtoupper($method);
        $encoded = $hasFile ? '[multipart upload]' : Util::encodeParameters(Util::objectsToIds($params), $apiMode);
        $isQuery = in_array($method, ['GET', 'DELETE'], true);

        if ($isQuery && $encoded !== '' && ! $hasFile) {
            return new Request($method, $absUrl . (str_contains($absUrl, '?') ? '&' : '?') . $encoded, $this->splitHeaders($headers));
        }

        return new Request($method, $absUrl, $this->splitHeaders($headers), $isQuery ? null : $encoded);
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    private function splitHeaders(array $headers): array
    {
        $split = [];

        foreach ($headers as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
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
