<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger;

use Override;
use Monolog\Logger;
use GuzzleHttp\Client;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;
use Motomedialab\OpenObserveLogger\Logging\CreateOpenObserveLogger;

final class OpenObserveLoggerServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/openobserve-logger.php', 'openobserve-logger');

        if (! config()->has('logging.channels.openobserve')) {
            config()->set('logging.channels.openobserve', ['driver' => 'openobserve']);
        }

        $this->app->singleton('openobserve-logger.client', fn (): Client => new Client([
            'timeout' => config('openobserve-logger.timeout'),
            'connect_timeout' => config('openobserve-logger.connect_timeout'),
            'http_errors' => false,
        ]));

        $this->app->singleton(BufferRegistry::class);

        $this->callAfterResolving('log', function (LogManager $log): void {
            $log->extend('openobserve', fn (Application $app, array $config): Logger => $app->make(CreateOpenObserveLogger::class)($config));
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/openobserve-logger.php' => config_path('openobserve-logger.php')], 'openobserve-logger-config');

        $this->app->terminating($this->flushBuffers(...));

        Queue::after($this->flushBuffers(...));
        Queue::exceptionOccurred($this->flushBuffers(...));
        Queue::failing($this->flushBuffers(...));
    }

    private function flushBuffers(): void
    {
        if ($this->app->resolved(BufferRegistry::class)) {
            $this->app->make(BufferRegistry::class)->flush();
        }
    }
}
