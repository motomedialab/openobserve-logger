<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

use Throwable;
use Motomedialab\OpenObserveLogger\Logging\EmergencyReporter;

/**
 * Reports HTTP capture failures to the emergency log, once per distinct failure per process,
 * so a broken config or hook that fails on every call cannot flood the log.
 */
final class CaptureFailureReporter
{
    private const MAX_REMEMBERED = 100;

    /**
     * @var array<string, true>
     */
    private static array $reported = [];

    public static function report(Throwable $throwable): void
    {
        try {
            $message = 'OpenObserve HTTP capture failed: ' . $throwable->getMessage();
            $fingerprint = hash('xxh128', $throwable::class . "\0" . $message);

            if (isset(CaptureFailureReporter::$reported[$fingerprint]) || count(CaptureFailureReporter::$reported) >= CaptureFailureReporter::MAX_REMEMBERED) {
                return;
            }

            CaptureFailureReporter::$reported[$fingerprint] = true;

            resolve(EmergencyReporter::class)->report($message, $throwable);
        } catch (Throwable) {
            return;
        }
    }

    public static function flushState(): void
    {
        CaptureFailureReporter::$reported = [];
    }
}
