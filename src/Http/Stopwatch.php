<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

final class Stopwatch
{
    public static function start(): int
    {
        return hrtime(true);
    }

    public static function elapsedMs(int $start): float
    {
        return round((hrtime(true) - $start) / 1_000_000, 2);
    }
}
