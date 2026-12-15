<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class CallsExampleApiAroundChildJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * @param  class-string  $child
     */
    public function __construct(public string $child)
    {
        //
    }

    public function handle(): void
    {
        rescue(fn () => Bus::dispatchSync(new ($this->child)()), report: false);

        Http::get('https://api.example.test/after-child');
    }
}
