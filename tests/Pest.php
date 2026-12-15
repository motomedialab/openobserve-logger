<?php

declare(strict_types=1);

use Motomedialab\OpenObserveLogger\Tests\TestCase;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

uses(TestCase::class)->in('Feature');
uses(VerifiesDoubles::class)->in('Feature');

function captureErrorLog(Closure $callback): string
{
    $emergencyLog = tempnam(sys_get_temp_dir(), 'o2');
    config(['logging.channels.emergency.path' => $emergencyLog]);

    try {
        $callback();

        return (string) file_get_contents($emergencyLog);
    } finally {
        unlink($emergencyLog);
    }
}
