<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Support;

use Throwable;
use WeakReference;
use Monolog\Handler\BufferHandler;
use Motomedialab\OpenObserveLogger\Reporters\EmergencyReporter;

/**
 * Holds buffers weakly, so channels that are built on demand or forgotten can be freed in long-running processes.
 */
final class BufferRegistry
{
    /**
     * @var array<int, WeakReference<BufferHandler>>
     */
    private array $handlers = [];

    public function __construct(private readonly EmergencyReporter $reporter)
    {
        //
    }

    public function track(BufferHandler $handler): void
    {
        $this->prune();

        $this->handlers[] = WeakReference::create($handler);
    }

    public function flush(): void
    {
        $this->prune();

        foreach ($this->handlers as $reference) {
            $handler = $reference->get();

            if (! $handler instanceof BufferHandler) {
                continue;
            }

            try {
                $handler->flush();
            } catch (Throwable $throwable) {
                $this->reporter->report('OpenObserve buffer flush failed: ' . $throwable->getMessage(), $throwable);
            }
        }
    }

    private function prune(): void
    {
        $this->handlers = array_values(array_filter($this->handlers, fn (WeakReference $reference): bool => $reference->get() instanceof BufferHandler));
    }
}
