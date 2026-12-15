<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests\Fixtures;

use Override;
use Monolog\LogRecord;
use Monolog\Formatter\FormatterInterface;

final class MessageOnlyFormatter implements FormatterInterface
{
    /**
     * @return array{m: string}
     */
    #[Override]
    public function format(LogRecord $record): array
    {
        return ['m' => $record->message];
    }

    /**
     * @param  array<LogRecord>  $records
     * @return array<int, array{m: string}>
     */
    #[Override]
    public function formatBatch(array $records): array
    {
        return array_values(array_map($this->format(...), $records));
    }
}
