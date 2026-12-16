<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Services;

use Psr\Http\Message\StreamInterface;
use Illuminate\Contracts\Config\Repository;

final readonly class BodyReader
{
    private const TRUNCATED = '…[truncated]';

    public function __construct(private Redactor $redactor, private Repository $config)
    {
        //
    }

    /**
     * @return array{body: ?string, bytes: ?int}
     */
    public function read(StreamInterface $body, string $contentType, string $contentEncoding = ''): array
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));
        $encoding = strtolower(trim($contentEncoding));
        $size = $body->getSize();

        if ($encoding !== '' && $encoding !== 'identity') {
            return ['body' => "[encoded body: $encoding]", 'bytes' => $size];
        }

        if (! $this->isTextLike($type)) {
            return ['body' => "[binary $type]", 'bytes' => $size];
        }

        if (! $body->isSeekable()) {
            return ['body' => '[stream not captured]', 'bytes' => $size];
        }

        $maxPayloadBytes = (int) $this->config->get('openobserve-logger.http.max_payload_bytes');

        if ($size !== null && $size > $maxPayloadBytes) {
            return ['body' => '[Payload too large]', 'bytes' => $size];
        }

        $contents = $this->readFromStart($body, $maxPayloadBytes + 1);

        if (strlen($contents) > $maxPayloadBytes) {
            return ['body' => '[Payload too large]', 'bytes' => $size];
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
        $maxBodyBytes = (int) $this->config->get('openobserve-logger.http.max_body_bytes');

        if (strlen($body) <= $maxBodyBytes) {
            return $body;
        }

        return mb_strcut($body, 0, $maxBodyBytes, 'UTF-8') . BodyReader::TRUNCATED;
    }
}
