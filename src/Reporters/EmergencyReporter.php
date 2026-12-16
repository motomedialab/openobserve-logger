<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Reporters;

use Throwable;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

final class EmergencyReporter
{
    private ?Logger $logger = null;

    private ?string $path = null;

    public function report(string $message, ?Throwable $exception = null): void
    {
        try {
            $this->logger()->warning($message, $exception instanceof Throwable ? ['exception' => $exception] : []);
        } catch (Throwable) {
            error_log($message);
        }
    }

    private function logger(): Logger
    {
        $path = (string) config('logging.channels.emergency.path', storage_path('logs/laravel.log'));

        if (! $this->logger instanceof Logger || $this->path !== $path) {
            $this->logger?->close();
            $this->logger = new Logger('openobserve-logger', [new StreamHandler($path, Level::Warning)]);
            $this->path = $path;
        }

        return $this->logger;
    }
}
