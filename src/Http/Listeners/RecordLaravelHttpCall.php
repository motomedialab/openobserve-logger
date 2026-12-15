<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http\Listeners;

use Throwable;
use Illuminate\Http\Client\Request;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Motomedialab\OpenObserveLogger\Http\PendingRequestTimer;
use Motomedialab\OpenObserveLogger\Http\CaptureFailureReporter;
use Motomedialab\OpenObserveLogger\Http\OutboundRequestRecorder;

final readonly class RecordLaravelHttpCall
{
    public function __construct(private Repository $config, private Container $container, private PendingRequestTimer $timer)
    {
        //
    }

    public function handle(RequestSending|ResponseReceived|ConnectionFailed $event): void
    {
        if (! $this->config->get('openobserve-logger.http.enabled')) {
            return;
        }

        try {
            if ($event instanceof RequestSending) {
                $this->timer->start($event->request->toPsrRequest());

                return;
            }

            $recorder = $this->container->make(OutboundRequestRecorder::class);
            $request = $event->request->toPsrRequest();

            if ($event instanceof ConnectionFailed) {
                $recorder->record($this->clientName($event->request), $request, null, $this->timer->elapsedMs($request), $event->exception);

                return;
            }

            $this->timer->forget($request);
            $totalTime = $event->response->handlerStats()['total_time'] ?? null;

            $recorder->record($this->clientName($event->request), $request, $event->response->toPsrResponse(), is_numeric($totalTime) ? round((float) $totalTime * 1000, 2) : null);
        } catch (Throwable $throwable) {
            CaptureFailureReporter::report($throwable);
        }
    }

    private function clientName(Request $request): string
    {
        // @phpstan-ignore function.alreadyNarrowedType (absent before Laravel 12.42)
        $attributes = method_exists($request, 'attributes') ? $request->attributes() : [];
        $client = $attributes['openobserve_client'] ?? null;

        return is_string($client) && $client !== '' ? $client : 'laravel-http';
    }
}
