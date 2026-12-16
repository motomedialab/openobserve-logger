<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Services;

use Throwable;
use Illuminate\Support\Carbon;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;

/**
 * Pauses ingests to one endpoint after a failure.
 *
 * The pause is shared through Laravel's cache so that every request, job and process skips a broken endpoint,
 * and is also kept in memory so a paused process does not read the cache for every batch.
 */
final class Cooldown
{
    public const string MEMORY = 'memory';

    private readonly string $key;

    private ?int $pausedUntil = null;

    /**
     * @param  ?string  $store  The cache store to share the pause through. Null uses the default store, `memory` keeps it in this process.
     */
    public function __construct(string $endpoint, private readonly int $seconds, private readonly ?string $store = null)
    {
        $this->key = 'openobserve-logger:paused:' . hash('sha1', $endpoint);
    }

    public function seconds(): int
    {
        return $this->seconds;
    }

    public function isActive(): bool
    {
        if ($this->seconds === 0) {
            return false;
        }

        if ($this->pausedUntil !== null && $this->now() < $this->pausedUntil) {
            return true;
        }

        $pausedUntil = $this->sharedPausedUntil();

        if ($pausedUntil === null || $this->now() >= $pausedUntil) {
            return false;
        }

        $this->pausedUntil = $pausedUntil;

        return true;
    }

    public function start(): void
    {
        if ($this->seconds === 0) {
            return;
        }

        $this->pausedUntil = $this->now() + $this->seconds;

        try {
            $this->cache()?->put($this->key, $this->pausedUntil, $this->seconds);
        } catch (Throwable) {
            // The in-memory pause still protects this process when the cache is unavailable.
        }
    }

    private function sharedPausedUntil(): ?int
    {
        try {
            $pausedUntil = $this->cache()?->get($this->key);
        } catch (Throwable) {
            return null;
        }

        return is_int($pausedUntil) ? $pausedUntil : null;
    }

    private function cache(): ?Repository
    {
        if ($this->store === Cooldown::MEMORY) {
            return null;
        }

        return resolve(Factory::class)->store($this->store);
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
