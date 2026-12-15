<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Monolog\Logger;
use GuzzleHttp\ClientInterface;
use Monolog\Handler\NullHandler;
use Monolog\Handler\BufferHandler;
use Monolog\Handler\HandlerInterface;

final class CreateOpenObserveLogger
{
    private const CHANNEL_KEYS = ['url', 'organisation', 'stream', 'username', 'password', 'buffer_limit', 'level', 'failure_cooldown'];

    public function __construct(
        private readonly BufferRegistry $buffers,
        private readonly ClientInterface $client,
        private readonly EmergencyReporter $reporter,
    ) {
        //
    }

    /**
     * @param  array<string, mixed>  $channelConfig
     */
    public function __invoke(array $channelConfig): Logger
    {
        $config = $this->resolveConfig($channelConfig);

        return new Logger((string) $config['stream'], [$this->handler($config)]);
    }

    /**
     * @param  array<string, mixed>  $channelConfig
     * @return array<string, mixed>
     */
    private function resolveConfig(array $channelConfig): array
    {
        $config = [];

        foreach (CreateOpenObserveLogger::CHANNEL_KEYS as $key) {
            $config[$key] = $channelConfig[$key] ?? config("openobserve-logger.$key");
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function handler(array $config): HandlerInterface
    {
        $url = (string) ($config['url'] ?? '');

        if ($url === '') {
            return new NullHandler();
        }

        $endpoint = sprintf('%s/api/%s/%s/_json', rtrim($url, '/'), rawurlencode((string) ($config['organisation'] ?? 'default')), rawurlencode((string) ($config['stream'] ?? 'default')));

        // @phpstan-ignore argument.type (monolog documents a literal union, but accepts any configured level name)
        $level = Logger::toMonologLevel((string) ($config['level'] ?? 'debug'));

        $handler = new OpenObserveHandler(
            $this->client,
            $endpoint,
            (string) ($config['username'] ?? ''),
            (string) ($config['password'] ?? ''),
            $this->reporter,
            $level,
            max(0, (int) ($config['failure_cooldown'] ?? 30)),
        );

        $buffer = new BufferHandler($handler, bufferLimit: $this->bufferLimit($config), level: $level, flushOnOverflow: true);

        $this->buffers->track($buffer);

        return $buffer;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function bufferLimit(array $config): int
    {
        $limit = (int) ($config['buffer_limit'] ?? 0);

        return $limit >= 1 ? $limit : max(1, (int) config('openobserve-logger.buffer_limit'));
    }
}
