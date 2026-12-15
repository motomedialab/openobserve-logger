<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests\Fixtures;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class CallsExampleApiJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public static ?Closure $probe = null;

    public static ?int $probeResult = null;

    public function handle(): void
    {
        Http::get('https://api.example.test/from-job');

        CallsExampleApiJob::$probeResult = CallsExampleApiJob::$probe instanceof Closure ? (CallsExampleApiJob::$probe)() : null;
    }
}
