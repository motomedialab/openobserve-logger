<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger;

use Override;
use Monolog\Logger;
use GuzzleHttp\Client;
use Illuminate\Log\LogManager;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Event;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\ServiceProvider;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Motomedialab\OpenObserveLogger\Services\Redactor;
use Motomedialab\OpenObserveLogger\Services\BodyReader;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Motomedialab\OpenObserveLogger\Support\BufferRegistry;
use Motomedialab\OpenObserveLogger\Support\JobOriginStack;
use Motomedialab\OpenObserveLogger\Reporters\EmergencyReporter;
use Motomedialab\OpenObserveLogger\Support\PendingRequestTimer;
use Motomedialab\OpenObserveLogger\Actions\CreateOpenObserveLogger;
use Motomedialab\OpenObserveLogger\Listeners\RecordLaravelHttpCall;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;

final class OpenObserveLoggerServiceProvider extends ServiceProvider
{
    /**
     * Named as strings so Octane stays optional.
     */
    private const array OCTANE_EVENTS = [
        'Laravel\\Octane\\Events\\RequestTerminated',
        'Laravel\\Octane\\Events\\TaskTerminated',
        'Laravel\\Octane\\Events\\TickTerminated',
    ];

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/openobserve-logger.php', 'openobserve-logger');

        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            $this->fillMissingHttpConfig();
        }

        if (! config()->has('logging.channels.openobserve')) {
            config()->set('logging.channels.openobserve', ['driver' => 'openobserve']);
        }

        $this->app->singleton('openobserve-logger.client', fn (): Client => new Client(['http_errors' => false, 'allow_redirects' => false]));

        $this->app->singleton(EmergencyReporter::class);
        $this->app->singleton(BufferRegistry::class);
        $this->app->singleton(PendingRequestTimer::class);

        $this->app->bind(CreateOpenObserveLogger::class, fn (Application $app): CreateOpenObserveLogger => new CreateOpenObserveLogger(
            $app->make(BufferRegistry::class),
            $app->make('openobserve-logger.client'),
            $app->make(EmergencyReporter::class),
        ));

        $this->app->scoped(OutboundRequestRecorder::class, fn (Application $app): OutboundRequestRecorder => new OutboundRequestRecorder(
            $app->make(Redactor::class),
            $app->make(BodyReader::class),
        ));

        $this->callAfterResolving('log', function (LogManager $log): void {
            $log->extend('openobserve', fn (Application $app, array $config): Logger => $app->make(CreateOpenObserveLogger::class)($config));
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/openobserve-logger.php' => config_path('openobserve-logger.php')], 'openobserve-logger-config');

        // Resolved now so the registry lives in the base container and is shared by every Octane sandbox cloned from it.
        $this->app->make(BufferRegistry::class);

        $this->app->terminating($this->flushBuffers(...));

        $jobs = new JobOriginStack();

        Event::listen([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class], function (JobProcessed|JobExceptionOccurred|JobFailed $event) use ($jobs): void {
            $this->flushBuffers();

            $jobs->finish($event->job);
        });

        if (class_exists(OpenObserveLoggerServiceProvider::OCTANE_EVENTS[0])) {
            Event::listen(OpenObserveLoggerServiceProvider::OCTANE_EVENTS, $this->flushBuffers(...));
        }

        if (config('openobserve-logger.http.enabled')) {
            $this->captureHttpClient($jobs);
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

    private function captureHttpClient(JobOriginStack $jobs): void
    {
        if (config('openobserve-logger.http.capture_laravel_client', true)) {
            Event::listen([RequestSending::class, ResponseReceived::class, ConnectionFailed::class], RecordLaravelHttpCall::class);
        }

        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $jobs->start($event->job));
    }

    /**
     * Uses the current container rather than the one this provider booted with, which Octane clones for each request.
     */
    private function flushBuffers(): void
    {
        $container = Container::getInstance();

        if ($container->resolved(BufferRegistry::class)) {
            $container->make(BufferRegistry::class)->flush();
        }
    }
}
