<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Throwable;
use Monolog\Handler\BufferHandler;

final class BufferRegistry
{
    /**
     * @var array<int, BufferHandler>
     */
    private array $handlers = [];

    public function track(BufferHandler $handler): void
    {
        $this->handlers[] = $handler;
    }

    public function flush(): void
    {
        foreach ($this->handlers as $handler) {
            try {
                $handler->flush();
            } catch (Throwable $throwable) {
                error_log('OpenObserve buffer flush failed: ' . $throwable->getMessage());
            }
        }
    }
}
