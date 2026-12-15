<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http\Listeners;

use Throwable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Motomedialab\OpenObserveLogger\Http\OutboundRequestRecorder;

final readonly class RecordLaravelHttpCall
{
    public function __construct(private Repository $config, private Container $container)
    {
        //
    }

    public function handle(ResponseReceived|ConnectionFailed $event): void
    {
        if (! $this->config->get('openobserve-logger.http.enabled')) {
            return;
        }

        try {
            $recorder = $this->container->make(OutboundRequestRecorder::class);

            if ($event instanceof ConnectionFailed) {
                $recorder->record('laravel-http', $event->request->toPsrRequest(), null, null, $event->exception);

                return;
            }

            $totalTime = $event->response->handlerStats()['total_time'] ?? null;

            $recorder->record('laravel-http', $event->request->toPsrRequest(), $event->response->toPsrResponse(), is_numeric($totalTime) ? (float) $totalTime * 1000 : null);
        } catch (Throwable) {
            return;
        }
    }
}
