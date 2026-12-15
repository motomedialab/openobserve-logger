<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Override;
use Throwable;
use Monolog\Level;
use RuntimeException;
use Monolog\LogRecord;
use Illuminate\Support\Carbon;
use GuzzleHttp\ClientInterface;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\AbstractProcessingHandler;

final class OpenObserveHandler extends AbstractProcessingHandler
{
    private readonly NormalizerFormatter $normalizer;

    private ?int $pausedUntil = null;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $endpoint,
        private readonly string $username,
        private readonly string $password,
        private readonly EmergencyReporter $reporter,
        Level|int|string $level = Level::Debug,
        private readonly int $failureCooldown = 30,
    ) {
        parent::__construct($level);

        $this->normalizer = new NormalizerFormatter();
    }

    /**
     * @param  array<int, LogRecord>  $records
     */
    #[Override]
    public function handleBatch(array $records): void
    {
        $this->send(array_filter($records, $this->isHandling(...)));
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
                'body' => '[' . implode(',', $documents) . ']',
                'headers' => ['Content-Type' => 'application/json'],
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

    private function encode(LogRecord $record): ?string
    {
        try {
            return json_encode($this->toDocument($record), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (Throwable $throwable) {
            $this->reporter->report('OpenObserve skipped a log record: ' . $throwable->getMessage(), $throwable);

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toDocument(LogRecord $record): array
    {
        return [
            ...(array) $this->normalizer->normalizeValue($record->context),
            '_timestamp' => (int) $record->datetime->format('Uu'),
            'level' => $record->level->getName(),
            'message' => $record->message,
            'extra' => $this->normalizer->normalizeValue($record->extra),
        ];
    }
}
