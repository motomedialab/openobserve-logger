<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests;

use Override;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;

class TestCase extends \Orchestra\Testbench\TestCase
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        $app['config']->set('openobserve-logger.http.enabled', true);
    }

    /**
     * @return array<int, class-string>
     */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [OpenObserveLoggerServiceProvider::class];
    }
}
