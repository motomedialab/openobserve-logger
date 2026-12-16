<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Services;

use stdClass;
use JsonException;
use Psr\Http\Message\UriInterface;
use Illuminate\Contracts\Config\Repository;
use Motomedialab\OpenObserveLogger\Support\RedactionDefaults;

final readonly class Redactor
{
    private const MASK = '[REDACTED]';

    private const TOO_COMPLEX = '[body not redacted: too complex]';

    private const URL_PATTERN = '~https?://[^\s"\'`<>]+~i';

    private const URL_TRAILING_PUNCTUATION = ')],.;:!?';

    private const USERINFO_PATTERN = '~^([a-z][a-z\d+.-]*://)[^/?#@\s]*@~i';

    private const QUERY_PAIR_PATTERN = '~(?<=[?&;#])([^=&#\s]+)=([^&#\s]*)~';

    private const FORM_PATTERN = '/^(?=\S*=)[^=&\s]++(?:=[^&\s]*+)?(?:&[^=&\s]++(?:=[^&\s]*+)?)*+$/';

    private const XML_ATTRIBUTE_PATTERN = '~(?<=\s)((?:[\w.-]+:)?([\w.-]+)\s*=\s*)("[^"]*+"|\'[^\']*+\')~';

    private const XML_ELEMENT_PATTERN = '~<((?:[\w.-]+:)?([\w.-]+))(\s[^<>]*+)?(?<!/)>(?:[^<]++|<!--.*?-->|<!\[CDATA\[.*?]]>)*+</\1\s*>~s';

    private const JSON_DECODE_FLAGS = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_BIGINT_AS_STRING;

    private const JSON_ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    private const URL_HEADERS = ['location', 'content-location', 'referer', 'link'];

    private const RELATIVE_URL_HEADERS = ['location', 'content-location'];

    private const JSON_LINES_TYPES = [
        'application/x-ndjson',
        'application/ndjson',
        'application/jsonl',
        'application/jsonlines',
        'application/x-jsonlines',
        'application/json-seq',
    ];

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
        $listed = $this->lookup('headers');
        $query = $this->lookup('query');
        $redacted = [];

        foreach ($headers as $name => $values) {
            $lowerName = strtolower((string) $name);

            $redacted[$name] = match (true) {
                isset($listed[$lowerName]) => [Redactor::MASK],
                in_array($lowerName, Redactor::URL_HEADERS, true) => array_map(fn (string $value): string => $this->urlHeader($lowerName, $value, $query), $values),
                default => $values,
            };
        }

        return $redacted;
    }

    public function uri(UriInterface|string $uri): string
    {
        return $this->redactUri((string) $uri, $this->lookup('query'));
    }

    /**
     * Redacts every URL in an exception message and drops anything after the first line,
     * where HTTP clients append a snippet of the response body.
     */
    public function message(string $message): string
    {
        $firstLine = rtrim(explode("\n", $message, 2)[0], "\r");

        return $this->urls($firstLine, $this->lookup('query'));
    }

    public function body(string $body, string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));
        $listed = $this->lookup('body');

        return match (true) {
            $type === 'application/x-www-form-urlencoded' => $this->encodedPairs($body, $listed),
            in_array($type, Redactor::JSON_LINES_TYPES, true) => $this->jsonLines($body, $listed),
            str_ends_with($type, 'json') => $this->json($body, $listed) ?? $this->maskText($body, $listed),
            str_contains($type, 'xml') => $this->xml($body, $listed),
            default => $this->sniff($body, $listed),
        };
    }

    /**
     * @param  'headers'|'query'|'body'  $list
     * @return array<array-key, int>
     */
    private function lookup(string $list): array
    {
        $defaults = match ($list) {
            'headers' => RedactionDefaults::HEADERS,
            'query' => RedactionDefaults::QUERY,
            'body' => RedactionDefaults::BODY,
        };

        $listed = array_flip($this->lowercased([...$defaults, ...(array) $this->config->get("openobserve-logger.http.redact.$list", [])]));
        $excepted = array_flip($this->lowercased((array) $this->config->get("openobserve-logger.http.redact_except.$list", [])));

        return array_diff_key($listed, $excepted);
    }

    /**
     * @param  array<mixed>  $entries
     * @return list<string>
     */
    private function lowercased(array $entries): array
    {
        return array_values(array_map(fn (mixed $entry): string => strtolower(strval($entry)), $entries));
    }

    /**
     * @param  array<array-key, int>  $query
     */
    private function urlHeader(string $name, string $value, array $query): string
    {
        if (in_array($name, Redactor::RELATIVE_URL_HEADERS, true) && ! str_contains($value, '://')) {
            return $this->redactUri($value, $query);
        }

        return $this->urls($value, $query);
    }

    /**
     * @param  array<array-key, int>  $query
     */
    private function urls(string $text, array $query): string
    {
        return preg_replace_callback(Redactor::URL_PATTERN, function (array $matches) use ($query): string {
            $url = rtrim($matches[0], Redactor::URL_TRAILING_PUNCTUATION);

            return $this->redactUri($url, $query) . substr($matches[0], strlen($url));
        }, $text) ?? Redactor::MASK;
    }

    /**
     * @param  array<array-key, int>  $query
     */
    private function redactUri(string $uri, array $query): string
    {
        $parts = parse_url($uri);

        if ($parts === false) {
            return $this->redactUnparsableUri($uri, $query);
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . ':' : '';
        $authority = isset($parts['host']) ? '//' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
        $queryString = isset($parts['query']) ? '?' . $this->encodedPairs($parts['query'], $query) : '';
        $fragment = match (true) {
            ! isset($parts['fragment']) => '',
            str_contains($parts['fragment'], '=') => '#' . $this->encodedPairs($parts['fragment'], $query),
            default => '#' . $parts['fragment'],
        };

        return $scheme . $authority . ($parts['path'] ?? '') . $queryString . $fragment;
    }

    /**
     * @param  array<array-key, int>  $query
     */
    private function redactUnparsableUri(string $uri, array $query): string
    {
        $withoutUserInfo = preg_replace(Redactor::USERINFO_PATTERN, '$1', $uri);

        if ($withoutUserInfo === null) {
            return Redactor::MASK;
        }

        return preg_replace_callback(
            Redactor::QUERY_PAIR_PATTERN,
            fn (array $matches): string => $this->isListedKey(urldecode($matches[1]), $query) ? $matches[1] . '=' . rawurlencode(Redactor::MASK) : $matches[0],
            $withoutUserInfo,
        ) ?? Redactor::MASK;
    }

    /**
     * Tries JSON, then form data, then XML, then masks listed keys in the text, so bodies with a missing or generic
     * content type are still redacted.
     *
     * @param  array<array-key, int>  $listed
     */
    private function sniff(string $body, array $listed): string
    {
        $json = $this->json($body, $listed);

        if ($json !== null) {
            return $json;
        }

        // preg_match returns false when PCRE gives up on a large body, so treat it as form data rather than store it raw.
        if (preg_match(Redactor::FORM_PATTERN, $body) !== 0) {
            return $this->encodedPairs($body, $listed);
        }

        if (str_starts_with(ltrim($body), '<')) {
            return $this->xml($body, $listed);
        }

        return $this->maskText($body, $listed);
    }

    /**
     * Masks the values of listed keys written as `"key": value` or `key=value` in text that could not be parsed,
     * such as truncated JSON.
     *
     * @param  array<array-key, int>  $listed
     */
    private function maskText(string $text, array $listed): string
    {
        if ($listed === []) {
            return $text;
        }

        $keys = implode('|', array_map(fn (int|string $key): string => preg_quote((string) $key, '~'), array_keys($listed)));

        $text = preg_replace('~("(?:' . $keys . ')"\s*+:\s*+)(?:"(?:[^"\\\\]++|\\\\.)*+"?|[^,}\]\s]++)~i', '$1"' . Redactor::MASK . '"', $text);

        if ($text === null) {
            return Redactor::TOO_COMPLEX;
        }

        return preg_replace('~((?<![\w.-])(?:' . $keys . ')\]*+)=[^&\s]*+~i', '$1=' . Redactor::MASK, $text) ?? Redactor::TOO_COMPLEX;
    }

    /**
     * @param  array<array-key, int>  $listed
     */
    private function jsonLines(string $body, array $listed): string
    {
        $lines = explode("\n", $body);

        foreach ($lines as $index => $line) {
            $record = trim($line, "\x1E\r\t ");

            if ($record === '') {
                continue;
            }

            $lines[$index] = substr_replace($line, $this->sniff($record, $listed), (int) strpos($line, $record), strlen($record));
        }

        return implode("\n", $lines);
    }

    /**
     * Masks listed attributes, and listed elements that hold only text or CDATA, matching local names and ignoring namespace prefixes.
     *
     * @param  array<array-key, int>  $listed
     */
    private function xml(string $body, array $listed): string
    {
        $body = preg_replace_callback(
            Redactor::XML_ATTRIBUTE_PATTERN,
            fn (array $matches): string => isset($listed[strtolower($matches[2])]) ? $matches[1] . $matches[3][0] . Redactor::MASK . $matches[3][0] : $matches[0],
            $body,
        );

        if ($body === null) {
            return Redactor::TOO_COMPLEX;
        }

        return preg_replace_callback(
            Redactor::XML_ELEMENT_PATTERN,
            fn (array $matches): string => isset($listed[strtolower($matches[2])]) ? '<' . $matches[1] . ($matches[3] ?? '') . '>' . Redactor::MASK . '</' . $matches[1] . '>' : $matches[0],
            $body,
        ) ?? Redactor::TOO_COMPLEX;
    }

    /**
     * @param  array<array-key, int>  $listed
     */
    private function json(string $body, array $listed): ?string
    {
        try {
            $decoded = json_decode($body, false, 512, Redactor::JSON_DECODE_FLAGS);

            if (! is_array($decoded) && ! $decoded instanceof stdClass) {
                return null;
            }

            if (preg_match('/\d{19}/', $body) !== 1) {
                return json_encode($this->redactStructure($decoded, $listed), Redactor::JSON_ENCODE_FLAGS);
            }

            $marker = "\0openobserve-bigint:" . bin2hex(random_bytes(8)) . ':';
            $marked = $this->markBigIntegers($decoded, json_decode($body, false, 512, JSON_INVALID_UTF8_SUBSTITUTE), $marker);
            $encoded = json_encode($this->redactStructure($marked, $listed), Redactor::JSON_ENCODE_FLAGS);

            return preg_replace('~"' . preg_quote(substr(json_encode($marker, JSON_THROW_ON_ERROR), 1, -1), '~') . '(-?\d++)"~', '$1', $encoded);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Big integers are decoded as strings to keep them exact. Comparing with a second decode, where they become
     * floats, finds them so they can be written back as numbers after the marker is stripped.
     */
    private function markBigIntegers(mixed $exact, mixed $approximate, string $marker): mixed
    {
        if ($exact instanceof stdClass && $approximate instanceof stdClass) {
            foreach (get_object_vars($exact) as $key => $item) {
                $exact->{$key} = $this->markBigIntegers($item, $approximate->{$key} ?? null, $marker);
            }

            return $exact;
        }

        if (is_array($exact) && is_array($approximate)) {
            foreach ($exact as $index => $item) {
                $exact[$index] = $this->markBigIntegers($item, $approximate[$index] ?? null, $marker);
            }

            return $exact;
        }

        return is_string($exact) && is_float($approximate) ? $marker . $exact : $exact;
    }

    /**
     * @param  array<array-key, int>  $listed
     */
    private function redactStructure(mixed $value, array $listed): mixed
    {
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = isset($listed[strtolower((string) $key)]) ? Redactor::MASK : $this->redactStructure($item, $listed);
            }

            return $value;
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redactStructure($item, $listed), $value);
        }

        return $value;
    }

    /**
     * @param  array<array-key, int>  $listed
     */
    private function encodedPairs(string $encoded, array $listed): string
    {
        $pairs = [];

        foreach (explode('&', $encoded) as $pair) {
            [$key] = explode('=', $pair, 2);

            $pairs[] = $this->isListedKey(urldecode($key), $listed) ? $key . '=' . rawurlencode(Redactor::MASK) : $pair;
        }

        return implode('&', $pairs);
    }

    /**
     * Matches the whole key or any of its bracket segments, so `auth[client_secret][value]` matches `client_secret`.
     *
     * @param  array<array-key, int>  $listed
     */
    private function isListedKey(string $key, array $listed): bool
    {
        $key = strtolower($key);

        if (isset($listed[$key])) {
            return true;
        }

        foreach (explode('[', str_replace(']', '', $key)) as $segment) {
            if (isset($listed[$segment])) {
                return true;
            }
        }

        return false;
    }
}
