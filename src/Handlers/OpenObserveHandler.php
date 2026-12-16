<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Handlers;

use Override;
use Throwable;
use Stringable;
use Monolog\Level;
use RuntimeException;
use Monolog\LogRecord;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Motomedialab\OpenObserveLogger\Services\Cooldown;
use Motomedialab\OpenObserveLogger\Reporters\EmergencyReporter;
use Motomedialab\OpenObserveLogger\Formatters\OpenObserveFormatter;

final class OpenObserveHandler extends AbstractProcessingHandler
{
    private const int JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private const int ERROR_BODY_BYTES = 300;

    private readonly OpenObserveFormatter $documentFormatter;

    private readonly Cooldown $cooldown;

    private bool $sending = false;

    /**
     * @param  ?Cooldown  $cooldown  Pauses sends after a failure. Defaults to a 30 second pause shared through the default cache store.
     * @param  array<string, mixed>  $requestOptions  Guzzle request options sent with every ingest, such as `timeout` and `headers`.
     * @param  array<string, mixed>  $fields  Static fields added to every record by the default formatter.
     * @param  ?string  $contextKey  Nests the context under this key in the default formatter.
     * @param  bool  $compress  Gzips the request body.
     * @param  int  $maxBatchBytes  Splits a batch into requests of at most this many bytes of uncompressed JSON. 0 sends it in one request.
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $endpoint,
        private readonly string $username,
        private readonly string $password,
        private readonly EmergencyReporter $reporter,
        Level|int|string $level = Level::Debug,
        ?Cooldown $cooldown = null,
        private readonly array $requestOptions = [],
        array $fields = [],
        ?string $contextKey = null,
        private readonly bool $compress = true,
        private readonly int $maxBatchBytes = 1048576,
    ) {
        parent::__construct($level);

        $this->documentFormatter = new OpenObserveFormatter($fields, $contextKey);
        $this->cooldown = $cooldown ?? new Cooldown($endpoint, 30);
    }

    /**
     * @param  array<int, LogRecord>  $records
     */
    #[Override]
    public function handleBatch(array $records): void
    {
        $this->send(array_map($this->processRecord(...), array_filter($records, $this->isHandling(...))));
    }

    #[Override]
    protected function getDefaultFormatter(): FormatterInterface
    {
        return $this->documentFormatter;
    }

    #[Override]
    protected function write(LogRecord $record): void
    {
        $this->send([$record]);
    }

    /**
     * @param  array<int, LogRecord>  $records
     */
    /**
     * Ignores records logged while a send is in progress, such as by a cache store that logs when the cooldown is
     * read. Without this, Monolog's buffer would flush the batch being sent a second time.
     *
     * @param  array<int, LogRecord>  $records
     */
    private function send(array $records): void
    {
        if ($this->sending || $records === []) {
            return;
        }

        $this->sending = true;

        try {
            if ($this->cooldown->isActive()) {
                return;
            }

            $documents = array_filter(array_map($this->encode(...), $records), is_string(...));

            foreach ($this->chunk($documents) as $chunk) {
                if (! $this->post('[' . implode(',', $chunk) . ']')) {
                    return;
                }
            }
        } finally {
            $this->sending = false;
        }
    }

    /**
     * Groups the documents into consecutive chunks whose JSON array stays within the max batch bytes.
     * A document that is bigger than the limit on its own gets a chunk to itself.
     *
     * @param  array<int, string>  $documents
     * @return array<int, non-empty-array<int, string>>
     */
    private function chunk(array $documents): array
    {
        if ($documents === []) {
            return [];
        }

        if ($this->maxBatchBytes <= 0) {
            return [array_values($documents)];
        }

        $chunks = [];
        $chunk = [];
        $bytes = 1;

        foreach ($documents as $document) {
            $size = strlen($document) + 1;

            if ($chunk !== [] && $bytes + $size > $this->maxBatchBytes) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 1;
            }

            $chunk[] = $document;
            $bytes += $size;
        }

        $chunks[] = $chunk;

        return $chunks;
    }

    private function post(string $json): bool
    {
        try {
            $response = $this->http->request('POST', $this->endpoint, $this->options($json));

            if ($response->getStatusCode() >= 300) {
                throw new RuntimeException($this->describeFailure($response));
            }
        } catch (Throwable $throwable) {
            $this->cooldown->start();

            $pause = $this->cooldown->seconds() > 0 ? sprintf(' Skipping sends for %d seconds.', $this->cooldown->seconds()) : '';

            $this->reporter->report(sprintf('OpenObserve ingest failed: %s.%s', $throwable->getMessage(), $pause), $throwable);

            return false;
        }

        $this->reportRejectedRecords($response);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(string $json): array
    {
        $headers = [...$this->extraHeaders(), 'Content-Type' => 'application/json'];
        $compressed = $this->compress && function_exists('gzencode') ? gzencode($json) : false;

        if ($compressed !== false) {
            $headers['Content-Encoding'] = 'gzip';
        }

        $options = [
            ...$this->requestOptions,
            'body' => $compressed === false ? $json : $compressed,
            'headers' => $headers,
        ];

        if ($this->username !== '') {
            $options['auth'] = [$this->username, $this->password];
        }

        return $options;
    }

    private function describeFailure(ResponseInterface $response): string
    {
        $description = 'HTTP ' . $response->getStatusCode();
        $errorMessage = $response->getHeaderLine('X-Error-Message');

        if ($errorMessage !== '') {
            $description .= ', ' . $errorMessage;
        }

        $body = $this->startOfBody($response);

        if ($body !== '') {
            $description .= ', response: ' . $body;
        }

        return $description;
    }

    private function startOfBody(ResponseInterface $response): string
    {
        try {
            $stream = $response->getBody();

            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $body = mb_scrub(Utils::copyToString($stream, OpenObserveHandler::ERROR_BODY_BYTES), 'UTF-8');
        } catch (Throwable) {
            return '';
        }

        return trim((string) preg_replace('/\s+/', ' ', $body));
    }

    /**
     * OpenObserve answers a 2xx with a per-stream count of the records it accepted and rejected.
     */
    private function reportRejectedRecords(ResponseInterface $response): void
    {
        try {
            $result = json_decode((string) $response->getBody(), true);
        } catch (Throwable) {
            return;
        }

        if (! is_array($result) || ! is_array($result['status'] ?? null)) {
            return;
        }

        foreach ($result['status'] as $status) {
            if (! is_array($status) || ! is_int($status['failed'] ?? null) || $status['failed'] <= 0) {
                continue;
            }

            $total = $status['failed'] + (is_int($status['successful'] ?? null) ? $status['successful'] : 0);
            $error = is_string($status['error'] ?? null) && $status['error'] !== '' ? ': ' . $status['error'] : '';

            $this->reporter->report(sprintf('OpenObserve rejected %d of %d records in stream %s%s', $status['failed'], $total, (string) ($status['name'] ?? 'unknown'), $error));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extraHeaders(): array
    {
        $headers = (array) ($this->requestOptions['headers'] ?? []);

        return array_filter($headers, fn (mixed $name): bool => ! in_array(strtolower((string) $name), ['content-type', 'content-encoding'], true), ARRAY_FILTER_USE_KEY);
    }

    private function encode(LogRecord $record): ?string
    {
        try {
            $formatted = $this->getFormatter()->format($record);

            if (is_array($formatted)) {
                return json_encode($formatted, OpenObserveHandler::JSON_FLAGS);
            }

            $formatted = is_scalar($formatted) || $formatted instanceof Stringable ? rtrim((string) $formatted, "\r\n") : $record->message;

            if (str_starts_with(ltrim($formatted), '{') && json_validate($formatted)) {
                return $formatted;
            }

            return json_encode([...$this->documentFormatter->format($record), 'message' => $formatted], OpenObserveHandler::JSON_FLAGS);
        } catch (Throwable $throwable) {
            $this->reporter->report('OpenObserve skipped a log record: ' . $throwable->getMessage(), $throwable);

            return null;
        }
    }
}
