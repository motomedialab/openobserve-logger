<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

use stdClass;
use JsonException;
use Psr\Http\Message\UriInterface;
use Illuminate\Contracts\Config\Repository;

final readonly class Redactor
{
    private const MASK = '[REDACTED]';

    private const URL_PATTERN = '~https?://[^\s"\'`<>]+~i';

    private const FORM_PATTERN = '/^[^=&\s]+=[^&\s]*(?:&[^=&\s]+(?:=[^&\s]*)?)*$/';

    public function __construct(private Repository $config)
    {
        //
    }

    /**
     * @param  array<string, array<string>>  $headers
     * @return array<string, array<string>>
     */
    public function headers(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $values) {
            $redacted[$name] = $this->isListed((string) $name, 'headers') ? [Redactor::MASK] : $values;
        }

        return $redacted;
    }

    public function uri(UriInterface|string $uri): string
    {
        $uri = (string) $uri;
        $parts = parse_url($uri);

        if ($parts === false) {
            return $uri;
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $query = isset($parts['query']) ? '?' . $this->encodedPairs($parts['query'], 'query') : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return $scheme . ($parts['host'] ?? '') . $port . ($parts['path'] ?? '') . $query . $fragment;
    }

    /**
     * Redacts every URL in an exception message and drops anything after the first line,
     * where HTTP clients append a snippet of the response body.
     */
    public function message(string $message): string
    {
        $firstLine = rtrim(explode("\n", $message, 2)[0], "\r");

        return (string) preg_replace_callback(Redactor::URL_PATTERN, fn (array $matches): string => $this->uri($matches[0]), $firstLine);
    }

    public function body(string $body, string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        if ($type === 'application/json' || str_ends_with($type, '+json')) {
            return $this->json($body) ?? $body;
        }

        if ($type === 'application/x-www-form-urlencoded') {
            return $this->encodedPairs($body, 'body');
        }

        if ($type === '') {
            return $this->json($body) ?? (preg_match(Redactor::FORM_PATTERN, $body) === 1 ? $this->encodedPairs($body, 'body') : $body);
        }

        return $body;
    }

    private function json(string $body): ?string
    {
        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);

            if (! is_array($decoded) && ! $decoded instanceof stdClass) {
                return null;
            }

            return json_encode($this->redactStructure($decoded), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            return null;
        }
    }

    private function redactStructure(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = $this->isListed((string) $key, 'body') ? Redactor::MASK : $this->redactStructure($item);
            }

            return $value;
        }

        if (is_array($value)) {
            return array_map($this->redactStructure(...), $value);
        }

        return $value;
    }

    private function encodedPairs(string $encoded, string $list): string
    {
        $pairs = [];

        foreach (explode('&', $encoded) as $pair) {
            [$key] = explode('=', $pair, 2);

            $pairs[] = $this->isListed($this->lastSegment(urldecode($key)), $list) || $this->isListed(urldecode($key), $list)
                ? $key . '=' . rawurlencode(Redactor::MASK)
                : $pair;
        }

        return implode('&', $pairs);
    }

    private function lastSegment(string $key): string
    {
        $key = (string) preg_replace('/(\[])+$/', '', $key);

        return preg_match('/\[([^\[\]]*)]$/', $key, $matches) === 1 ? $matches[1] : $key;
    }

    private function isListed(string $key, string $list): bool
    {
        $entries = array_map(strtolower(...), array_map(strval(...), (array) $this->config->get("openobserve-logger.http.redact.$list")));

        return in_array(strtolower($key), $entries, true);
    }
}
