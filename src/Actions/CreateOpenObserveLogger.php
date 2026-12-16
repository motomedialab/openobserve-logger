<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Actions;

use Monolog\Logger;
use GuzzleHttp\ClientInterface;
use Monolog\Handler\NullHandler;
use Monolog\Handler\BufferHandler;
use Monolog\Handler\HandlerInterface;
use Motomedialab\OpenObserveLogger\Services\Cooldown;
use Motomedialab\OpenObserveLogger\Support\BufferRegistry;
use Motomedialab\OpenObserveLogger\Handlers\OpenObserveHandler;
use Motomedialab\OpenObserveLogger\Reporters\EmergencyReporter;

final class CreateOpenObserveLogger
{
    private const array CHANNEL_KEYS = ['url', 'organisation', 'stream', 'username', 'password', 'timeout', 'connect_timeout', 'buffer_limit', 'level', 'failure_cooldown', 'cooldown_store', 'compress', 'max_batch_bytes', 'context_key'];

    private const array MERGED_KEYS = ['headers', 'guzzle', 'fields'];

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
        $name = (string) ($channelConfig['name'] ?? $config['stream']);

        return new Logger($name, [$this->handler($config, $channelConfig)], $this->processors($channelConfig));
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

        foreach (CreateOpenObserveLogger::MERGED_KEYS as $key) {
            $config[$key] = [...(array) config("openobserve-logger.$key", []), ...(array) ($channelConfig[$key] ?? [])];
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $channelConfig
     */
    private function handler(array $config, array $channelConfig): HandlerInterface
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
            new Cooldown($endpoint, max(0, (int) ($config['failure_cooldown'] ?? 30)), isset($config['cooldown_store']) ? (string) $config['cooldown_store'] : null),
            $this->requestOptions($config),
            $this->fields($config),
            isset($config['context_key']) ? (string) $config['context_key'] : null,
            (bool) ($config['compress'] ?? true),
            max(0, (int) ($config['max_batch_bytes'] ?? 1048576)),
        );

        $formatter = $channelConfig['formatter'] ?? 'default';

        if ($formatter !== 'default') {
            $handler->setFormatter(resolve((string) $formatter, (array) ($channelConfig['formatter_with'] ?? [])));
        }

        $buffer = new BufferHandler($handler, bufferLimit: max(0, (int) $config['buffer_limit']), level: $level, flushOnOverflow: true);

        $this->buffers->track($buffer);

        return $buffer;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function requestOptions(array $config): array
    {
        return [
            ...$config['guzzle'],
            'timeout' => (float) $config['timeout'],
            'connect_timeout' => (float) $config['connect_timeout'],
            'headers' => $config['headers'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function fields(array $config): array
    {
        return [
            'app' => config('app.name'),
            'environment' => config('app.env'),
            'hostname' => gethostname(),
            ...$config['fields'],
        ];
    }

    /**
     * Mirrors the `processors` option of Laravel's `monolog` driver.
     *
     * @param  array<string, mixed>  $channelConfig
     * @return array<int, callable>
     */
    private function processors(array $channelConfig): array
    {
        return array_values(array_map(
            fn (mixed $processor): callable => is_array($processor)
                ? resolve((string) $processor['processor'], (array) ($processor['with'] ?? []))
                : resolve((string) $processor),
            (array) ($channelConfig['processors'] ?? []),
        ));
    }
}
