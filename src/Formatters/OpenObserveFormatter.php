<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Formatters;

use Override;
use Monolog\LogRecord;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\NormalizerFormatter;

final readonly class OpenObserveFormatter implements FormatterInterface
{
    private NormalizerFormatter $normalizer;

    /**
     * @param  array<string, mixed>  $fields  Static fields added to every record, before the context.
     * @param  ?string  $contextKey  Nests the context under this key. Null or empty spreads it at the top level.
     */
    public function __construct(private array $fields = [], private ?string $contextKey = null)
    {
        $this->normalizer = new NormalizerFormatter();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function format(LogRecord $record): array
    {
        return [
            ...(array) $this->normalizer->normalizeValue($this->fields),
            ...$this->context($record),
            '_timestamp' => (int) $record->datetime->format('Uu'),
            'level' => $record->level->getName(),
            'message' => $record->message,
            'extra' => $this->normalizer->normalizeValue($record->extra),
            'channel' => $record->channel,
        ];
    }

    /**
     * @param  array<LogRecord>  $records
     * @return array<int, array<string, mixed>>
     */
    #[Override]
    public function formatBatch(array $records): array
    {
        return array_values(array_map($this->format(...), $records));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function context(LogRecord $record): array
    {
        $context = (array) $this->normalizer->normalizeValue($record->context);

        if ($this->contextKey === null || $this->contextKey === '') {
            return $context;
        }

        return $context === [] ? [] : [$this->contextKey => $context];
    }
}
