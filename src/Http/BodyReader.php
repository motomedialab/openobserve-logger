<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Http;

use Psr\Http\Message\StreamInterface;
use Illuminate\Contracts\Config\Repository;

final readonly class BodyReader
{
    private const TRUNCATED = '…[truncated]';

    public function __construct(private Redactor $redactor, private Repository $config)
    {
    }

    /**
     * @return array{body: ?string, bytes: ?int}
     */
    public function read(StreamInterface $body, string $contentType): array
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));
        $size = $body->getSize();

        if (! $this->isTextLike($type)) {
            return ['body' => "[binary {$type}]", 'bytes' => $size];
        }

        if (! $body->isSeekable()) {
            return ['body' => '[stream not captured]', 'bytes' => $size];
        }

        $maxParseBytes = (int) $this->config->get('openobserve-logger.http.max_parse_bytes', 2097152);

        if ($size !== null && $size > $maxParseBytes) {
            return ['body' => '[body too large to capture]', 'bytes' => $size];
        }

        $contents = $this->readFromStart($body, $maxParseBytes + 1);

        if (strlen($contents) > $maxParseBytes) {
            return ['body' => '[body too large to capture]', 'bytes' => $size];
        }

        if ($contents === '') {
            return ['body' => null, 'bytes' => 0];
        }

        return ['body' => $this->truncate($this->redactor->body($contents, $type)), 'bytes' => $size ?? strlen($contents)];
    }

    private function isTextLike(string $type): bool
    {
        return $type === ''
            || str_starts_with($type, 'text/')
            || str_ends_with($type, 'json')
            || str_contains($type, 'xml')
            || $type === 'application/x-www-form-urlencoded'
            || $type === 'application/javascript';
    }

    private function readFromStart(StreamInterface $body, int $limit): string
    {
        $position = $body->tell();
        $contents = '';

        try {
            $body->rewind();

            while (! $body->eof() && strlen($contents) < $limit) {
                $chunk = $body->read(min(8192, $limit - strlen($contents)));

                if ($chunk === '') {
                    break;
                }

                $contents .= $chunk;
            }
        } finally {
            $body->seek($position);
        }

        return $contents;
    }

    private function truncate(string $body): string
    {
        $maxBodyBytes = (int) $this->config->get('openobserve-logger.http.max_body_bytes', 65536);

        if (strlen($body) <= $maxBodyBytes) {
            return $body;
        }

        return mb_strcut($body, 0, $maxBodyBytes, 'UTF-8') . self::TRUNCATED;
    }
}
