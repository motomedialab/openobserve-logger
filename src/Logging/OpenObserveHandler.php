<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Override;
use Throwable;
use Monolog\Level;
use RuntimeException;
use Monolog\LogRecord;
use GuzzleHttp\ClientInterface;
use Monolog\Handler\AbstractProcessingHandler;

final class OpenObserveHandler extends AbstractProcessingHandler
{
    public function __construct(private readonly ClientInterface $http, private readonly string $endpoint, private readonly string $username, private readonly string $password, Level|int|string $level = Level::Debug)
    {
        parent::__construct($level);
    }

    /**
     * @param  array<int, LogRecord>  $records
     */
    #[Override]
    public function handleBatch(array $records): void
    {
        $this->send($records);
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
        if ($records === []) {
            return;
        }

        try {
            $options = [
                'body' => json_encode(array_map($this->toDocument(...), array_values($records)), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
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
            error_log('OpenObserve ingest failed: ' . $throwable->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toDocument(LogRecord $record): array
    {
        return [
            '_timestamp' => (int) $record->datetime->format('Uu'),
            'level' => $record->level->getName(),
            'message' => $record->message,
            ...$record->context,
            'extra' => $record->extra,
        ];
    }
}
