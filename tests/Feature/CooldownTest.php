<?php

declare(strict_types=1);

use JMac\Testing\Double;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\Factory;
use Motomedialab\OpenObserveLogger\Services\Cooldown;

const COOLDOWN_ENDPOINT = 'https://o2.example.test/api/default/default/_json';

function cooldownKey(): string
{
    return 'openobserve-logger:paused:' . sha1(COOLDOWN_ENDPOINT);
}

function bindThrowingCache(): void
{
    $cache = Double::for(Factory::class);
    $cache->allows('store')->throws(new RuntimeException('cache down'));

    app()->instance(Factory::class, $cache);
    app()->instance('cache', $cache);
}

it('stores the paused-until time in the cache for the cooldown', function (): void {
    (new Cooldown(COOLDOWN_ENDPOINT, 30))->start();

    expect(Cache::get(cooldownKey()))->toBe(now()->getTimestamp() + 30);

    $this->travel(31)->seconds();

    expect(Cache::has(cooldownKey()))->toBeFalse();
});

it('shares a pause with other instances for the same endpoint', function (): void {
    (new Cooldown(COOLDOWN_ENDPOINT, 30))->start();

    expect((new Cooldown(COOLDOWN_ENDPOINT, 30))->isActive())->toBeTrue()
        ->and((new Cooldown('https://other.example.test/api/default/default/_json', 30))->isActive())->toBeFalse();

    $this->travel(31)->seconds();

    expect((new Cooldown(COOLDOWN_ENDPOINT, 30))->isActive())->toBeFalse();
});

it('keeps a pause in memory once it has been read from the cache', function (): void {
    (new Cooldown(COOLDOWN_ENDPOINT, 30))->start();
    $cooldown = new Cooldown(COOLDOWN_ENDPOINT, 30);
    expect($cooldown->isActive())->toBeTrue();

    Cache::forget(cooldownKey());

    expect($cooldown->isActive())->toBeTrue();
});

it('uses the named cache store', function (): void {
    config(['cache.stores.second' => ['driver' => 'array']]);

    (new Cooldown(COOLDOWN_ENDPOINT, 30, 'second'))->start();

    expect(Cache::store('second')->has(cooldownKey()))->toBeTrue()
        ->and(Cache::has(cooldownKey()))->toBeFalse();
});

it('keeps the pause in this process only with the memory store', function (): void {
    $cooldown = new Cooldown(COOLDOWN_ENDPOINT, 30, Cooldown::MEMORY);
    $cooldown->start();

    expect($cooldown->isActive())->toBeTrue()
        ->and(Cache::has(cooldownKey()))->toBeFalse()
        ->and((new Cooldown(COOLDOWN_ENDPOINT, 30, Cooldown::MEMORY))->isActive())->toBeFalse();
});

it('never pauses with a cooldown of 0', function (): void {
    $cooldown = new Cooldown(COOLDOWN_ENDPOINT, 0);
    $cooldown->start();

    expect($cooldown->isActive())->toBeFalse()
        ->and(Cache::has(cooldownKey()))->toBeFalse();
});

it('falls back to memory when the cache throws', function (): void {
    bindThrowingCache();
    $cooldown = new Cooldown(COOLDOWN_ENDPOINT, 30);

    expect(fn () => $cooldown->start())->not->toThrow(Throwable::class)
        ->and($cooldown->isActive())->toBeTrue()
        ->and((new Cooldown(COOLDOWN_ENDPOINT, 30))->isActive())->toBeFalse();

    $this->travel(31)->seconds();

    expect($cooldown->isActive())->toBeFalse();
});

it('falls back to memory when the store does not exist', function (): void {
    $cooldown = new Cooldown(COOLDOWN_ENDPOINT, 30, 'missing');

    expect(fn () => $cooldown->start())->not->toThrow(Throwable::class)
        ->and($cooldown->isActive())->toBeTrue();
});
