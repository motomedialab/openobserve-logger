<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Listeners;

use Throwable;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Motomedialab\OpenObserveLogger\Support\PendingRequestTimer;
use Motomedialab\OpenObserveLogger\Reporters\CaptureFailureReporter;
use Motomedialab\OpenObserveLogger\Services\OutboundRequestRecorder;

/**
 * Resolves its services from the current container rather than the event dispatcher's, which Octane clones for each request.
 */
final readonly class RecordLaravelHttpCall
{
    public function handle(RequestSending|ResponseReceived|ConnectionFailed $event): void
    {
        if (! config('openobserve-logger.http.enabled')) {
            return;
        }

        try {
            $container = Container::getInstance();
            $timer = $container->make(PendingRequestTimer::class);

            if ($event instanceof RequestSending) {
                $timer->start($event->request->toPsrRequest());

                return;
            }

            $recorder = $container->make(OutboundRequestRecorder::class);
            $request = $event->request->toPsrRequest();

            if ($event instanceof ConnectionFailed) {
                $recorder->record($this->clientName($event->request), $request, null, $timer->elapsedMs($request), $event->exception);

                return;
            }

            $timer->forget($request);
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
