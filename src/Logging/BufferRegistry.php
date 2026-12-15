<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use WeakMap;
use Throwable;
use Monolog\Handler\BufferHandler;

final class BufferRegistry
{
    /**
     * @var WeakMap<BufferHandler, true>
     */
    private WeakMap $handlers;

    public function __construct()
    {
        $this->handlers = new WeakMap();
    }

    public function track(BufferHandler $handler): void
    {
        $this->handlers[$handler] = true;
    }

    public function flush(): void
    {
        foreach ($this->handlers as $handler => $tracked) {
            try {
                $handler->flush();
            } catch (Throwable $throwable) {
                error_log('OpenObserve buffer flush failed: ' . $throwable->getMessage());
            }
        }
    }
}
