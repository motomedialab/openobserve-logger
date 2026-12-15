<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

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
    }

    public function getUserAgentInfo(): array
    {
        return method_exists($this->inner, 'getUserAgentInfo') ? $this->inner->getUserAgentInfo() : [];
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $start = hrtime(true);
        $request = $this->psrRequest($method, $absUrl, $headers, $params, $hasFile, $apiMode);

        try {
            $result = $this->inner->request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
        } catch (ApiConnectionException $exception) {
            $this->recorder->record('stripe', $request, null, $this->elapsed($start), $exception);

            throw $exception;
        }

        [$body, $status, $responseHeaders] = $result;

        $this->recorder->record('stripe', $request, new Response((int) $status, $this->plainHeaders($responseHeaders), (string) $body), $this->elapsed($start));

        return $result;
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
     * @return array<string, string>
     */
    private function plainHeaders(iterable $headers): array
    {
        return array_map(strval(...), is_array($headers) ? $headers : iterator_to_array($headers));
    }

    private function elapsed(int|float $start): float
    {
        return round((hrtime(true) - $start) / 1_000_000, 2);
    }
}
