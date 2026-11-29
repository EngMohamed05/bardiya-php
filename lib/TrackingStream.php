<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

use GuzzleHttp\ClientInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A live `text/event-stream` of one tracking session.
 *
 * Guzzle performs the request with `stream => true`; frames are read lazily as
 * the iterator advances, so a long-lived stream does not buffer in memory:
 *
 * ```php
 * foreach ($client->streamSession($sessionId) as $frame) {
 *     if ($frame->type === 'location') { ... }
 * }
 * ```
 *
 * The platform does not support `Last-Event-ID` resume: reconnect and re-read
 * the snapshot. A rejected stream throws {@see BardiyaException} when opened,
 * never as a silent empty iterator.
 */
final class TrackingStream implements \IteratorAggregate
{
    private StreamInterface $body;
    private string $buffer = '';
    private bool $eof = false;
    private bool $closed = false;

    private function __construct(StreamInterface $body)
    {
        $this->body = $body;
    }

    public static function open(ClientInterface $client, string $url, string $bearer): self
    {
        $response = $client->request('GET', $url, [
            'stream' => true,
            'http_errors' => false,
            'headers' => [
                'Accept' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'Authorization' => 'Bearer ' . $bearer,
            ],
        ]);

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $headers = [];
            foreach ($response->getHeaders() as $name => $values) {
                $headers[$name] = $values;
            }
            throw BardiyaException::fromResponse(
                $status,
                $headers,
                (string) $response->getBody(),
                BardiyaTransport::retryAfterSeconds($headers)
            );
        }

        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if (!str_contains($contentType, 'text/event-stream')) {
            throw new BardiyaException(
                'Expected text/event-stream, got "' . $contentType . '".',
                $status,
                'protocol_error',
                $response->getHeaderLine('X-Bardiya-Request-Id') ?: null,
                [],
                null,
                false
            );
        }

        return new self($response->getBody());
    }

    /** @return \Generator<int, SseFrame> */
    public function getIterator(): \Generator
    {
        $type = null;
        $id = null;
        $data = [];

        while (($line = $this->readLine()) !== null) {
            if ($line === '') {
                if ($data !== []) {
                    yield new SseFrame($type, $id, implode("\n", $data));
                }
                $type = null;
                $id = null;
                $data = [];
                continue;
            }
            if (str_starts_with($line, ':')) {
                continue; // comment / keep-alive
            }
            $parts = explode(':', $line, 2);
            $field = $parts[0];
            $value = $parts[1] ?? '';
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            if ($field === 'event') {
                $type = $value;
            } elseif ($field === 'id') {
                $id = $value;
            } elseif ($field === 'data') {
                $data[] = $value;
            }
        }

        if ($data !== []) {
            yield new SseFrame($type, $id, implode("\n", $data));
        }
    }

    /** Releases the underlying HTTP stream. Safe to call twice. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->body->close();
    }

    private function readLine(): ?string
    {
        while (true) {
            $position = strpos($this->buffer, "\n");
            if ($position !== false) {
                $line = substr($this->buffer, 0, $position);
                $this->buffer = substr($this->buffer, $position + 1);
                return rtrim($line, "\r");
            }
            if ($this->eof) {
                if ($this->buffer === '') {
                    return null;
                }
                $line = $this->buffer;
                $this->buffer = '';
                return rtrim($line, "\r");
            }
            $chunk = $this->body->read(8192);
            if ($chunk === '') {
                $this->eof = true;
                continue;
            }
            $this->buffer .= $chunk;
        }
    }
}
