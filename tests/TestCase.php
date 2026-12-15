<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests;

use Override;
use Motomedialab\OpenObserveLogger\OpenObserveLogger;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    #[Override]
    protected function setUp(): void
    {
        OpenObserveLogger::flushState();

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        OpenObserveLogger::flushState();

        parent::tearDown();
    }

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
