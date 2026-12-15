<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger;

use Override;
use Monolog\Logger;
use GuzzleHttp\Client;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\ServiceProvider;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Events\RequestSending;
use Motomedialab\OpenObserveLogger\Http\Redactor;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Motomedialab\OpenObserveLogger\Http\BodyReader;
use Motomedialab\OpenObserveLogger\Logging\BufferRegistry;
use Motomedialab\OpenObserveLogger\Http\PendingRequestTimer;
use Motomedialab\OpenObserveLogger\Logging\EmergencyReporter;
use Motomedialab\OpenObserveLogger\Http\OutboundRequestRecorder;
use Motomedialab\OpenObserveLogger\Logging\CreateOpenObserveLogger;
use Motomedialab\OpenObserveLogger\Http\Listeners\RecordLaravelHttpCall;

final class OpenObserveLoggerServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/openobserve-logger.php', 'openobserve-logger');
        $this->fillMissingHttpConfig();

        if (! config()->has('logging.channels.openobserve')) {
            config()->set('logging.channels.openobserve', ['driver' => 'openobserve']);
        }

        $this->app->singleton('openobserve-logger.client', fn (): Client => new Client(['http_errors' => false]));

        $this->app->singleton(EmergencyReporter::class);
        $this->app->singleton(BufferRegistry::class);
        $this->app->singleton(PendingRequestTimer::class);

        $this->app->bind(CreateOpenObserveLogger::class, fn (Application $app): CreateOpenObserveLogger => new CreateOpenObserveLogger(
            $app->make(BufferRegistry::class),
            $app->make('openobserve-logger.client'),
            $app->make(EmergencyReporter::class),
        ));

        $this->app->singleton(OutboundRequestRecorder::class, fn (Application $app): OutboundRequestRecorder => new OutboundRequestRecorder(
            resolve(Redactor::class),
            resolve(BodyReader::class),
            Log::channel(config('openobserve-logger.http.channel')),
            $app,
        ));

        $this->callAfterResolving('log', function (LogManager $log): void {
            $log->extend('openobserve', fn (Application $app, array $config): Logger => $app->make(CreateOpenObserveLogger::class)($config));
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/openobserve-logger.php' => config_path('openobserve-logger.php')], 'openobserve-logger-config');

        $this->app->terminating($this->flushBuffers(...));

        Queue::after($this->finishJob(...));
        Queue::exceptionOccurred($this->finishJob(...));
        Queue::failing($this->finishJob(...));

        if (config('openobserve-logger.http.enabled')) {
            $this->captureHttpClient();
        }
    }

    private function fillMissingHttpConfig(): void
    {
        $defaults = require __DIR__ . '/../config/openobserve-logger.php';
        $http = (array) config('openobserve-logger.http', []);

        $http['redact'] = (array) ($http['redact'] ?? []) + $defaults['http']['redact'];
        $http['redact_except'] = (array) ($http['redact_except'] ?? []) + $defaults['http']['redact_except'];

        config()->set('openobserve-logger.http', $http + $defaults['http']);
    }

    private function captureHttpClient(): void
    {
        if (config('openobserve-logger.http.capture_laravel_client', true)) {
            Event::listen([RequestSending::class, ResponseReceived::class, ConnectionFailed::class], RecordLaravelHttpCall::class);
        }

        Queue::before(function (JobProcessing $event): void {
            Context::addHidden('openobserve_job', $event->job->resolveName());
        });
    }

    private function finishJob(): void
    {
        $this->flushBuffers();

        Context::forgetHidden('openobserve_job');
    }

    private function flushBuffers(): void
    {
        if ($this->app->resolved(BufferRegistry::class)) {
            $this->app->make(BufferRegistry::class)->flush();
        }
    }
}
