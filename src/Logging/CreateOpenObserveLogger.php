<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Logging;

use Monolog\Logger;
use Monolog\Handler\NullHandler;
use Monolog\Handler\BufferHandler;
use Monolog\Handler\HandlerInterface;

final class CreateOpenObserveLogger
{
    private const CHANNEL_KEYS = ['url', 'organisation', 'stream', 'username', 'password', 'buffer_limit'];

    public function __construct(private readonly BufferRegistry $buffers)
    {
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

        foreach (self::CHANNEL_KEYS as $key) {
            $config[$key] = $channelConfig[$key] ?? config("openobserve-logger.{$key}");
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

        $handler = new OpenObserveHandler(resolve('openobserve-logger.client'), $endpoint, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''));

        $buffer = new BufferHandler($handler, bufferLimit: $this->bufferLimit($config), flushOnOverflow: true);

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
