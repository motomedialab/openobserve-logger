<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Tests;

use Override;
use Motomedialab\OpenObserveLogger\OpenObserveLoggerServiceProvider;

class TestCase extends \Orchestra\Testbench\TestCase
{
    /**
     * @return array<int, class-string>
     */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [OpenObserveLoggerServiceProvider::class];
    }
}
