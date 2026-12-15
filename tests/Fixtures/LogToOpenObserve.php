<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests\Fixtures;

use Illuminate\Support\Facades\Log;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

final class LogToOpenObserve implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $message)
    {
        //
    }

    public function handle(): void
    {
        Log::channel('openobserve')->info($this->message);
    }
}
