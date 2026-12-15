<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Override;
use Throwable;
use Stringable;
use Monolog\Level;
use RuntimeException;
use Monolog\LogRecord;
use Illuminate\Support\Carbon;
use GuzzleHttp\ClientInterface;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;

final class OpenObserveHandler extends AbstractProcessingHandler
{
    private const int JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private readonly OpenObserveFormatter $documentFormatter;

    private ?int $pausedUntil = null;

    /**
     * @param  array<string, mixed>  $requestOptions  Guzzle request options sent with every ingest, such as `timeout` and `headers`.
     * @param  array<string, mixed>  $fields  Static fields added to every record by the default formatter.
     * @param  ?string  $contextKey  Nests the context under this key in the default formatter.
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $endpoint,
        private readonly string $username,
        private readonly string $password,
        private readonly EmergencyReporter $reporter,
        Level|int|string $level = Level::Debug,
        private readonly int $failureCooldown = 30,
        private readonly array $requestOptions = [],
        array $fields = [],
        ?string $contextKey = null,
    ) {
        parent::__construct($level);

        $this->documentFormatter = new OpenObserveFormatter($fields, $contextKey);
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
    private function send(array $records): void
    {
        if ($records === [] || $this->isPaused()) {
            return;
        }

        $documents = array_filter(array_map($this->encode(...), $records), is_string(...));

        if ($documents === []) {
            return;
        }

        try {
            $options = [
                ...$this->requestOptions,
                'body' => '[' . implode(',', $documents) . ']',
                'headers' => [...$this->extraHeaders(), 'Content-Type' => 'application/json'],
            ];

            if ($this->username !== '') {
                $options['auth'] = [$this->username, $this->password];
            }

            $response = $this->http->request('POST', $this->endpoint, $options);

            if ($response->getStatusCode() >= 300) {
                throw new RuntimeException('HTTP ' . $response->getStatusCode());
            }
        } catch (Throwable $throwable) {
            $this->pausedUntil = $this->now() + $this->failureCooldown;

            $this->reporter->report(sprintf('OpenObserve ingest failed: %s. Skipping sends for %d seconds.', $throwable->getMessage(), $this->failureCooldown), $throwable);
        }
    }

    private function isPaused(): bool
    {
        return $this->pausedUntil !== null && $this->now() < $this->pausedUntil;
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    /**
     * @return array<string, mixed>
     */
    private function extraHeaders(): array
    {
        $headers = (array) ($this->requestOptions['headers'] ?? []);

        return array_filter($headers, fn (mixed $name): bool => strcasecmp((string) $name, 'Content-Type') !== 0, ARRAY_FILTER_USE_KEY);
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
