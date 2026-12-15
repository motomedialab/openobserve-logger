<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests;

use Override;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;

abstract class TestCase extends OrchestraTestCase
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
