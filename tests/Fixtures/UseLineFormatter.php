<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests\Fixtures;

use Illuminate\Log\Logger;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\FormattableHandlerInterface;

final class UseLineFormatter
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter(new LineFormatter('%message% via tap'));
            }
        }
    }
}
