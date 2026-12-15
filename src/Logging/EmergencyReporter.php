<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Throwable;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

final class EmergencyReporter
{
    private ?Logger $logger = null;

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
        $path = config('logging.channels.emergency.path', storage_path('logs/laravel.log'));

        return $this->logger ??= new Logger('openobserve-logger', [new StreamHandler((string) $path, Level::Warning)]);
    }
}
