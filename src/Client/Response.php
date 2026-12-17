<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Elasticsearch\Client\Exceptions\ArrayAccessException;

/**
 * An Elasticsearch response, read like elasticsearch-php's Elasticsearch
 * response: array access and property access on the decoded JSON, plus
 * asArray(), asObject(), asString(), asBool() and getStatusCode().
 *
 * The body is decoded once, on first use, and the raw string is then dropped
 * so a large response is not held twice. The decoded array and, on first
 * property access or asObject(), the decoded object are kept, so repeated
 * access never decodes again. asString() after decoding re-encodes the
 * decoded array (same data, but an empty JSON object comes back as `[]`, and
 * so does asObject() built after the raw body was dropped); call asString()
 * first to keep the original bytes. A response
 * streamed to a file (the `sink` option of Client::request()) keeps no body
 * in memory and reads the file when asked for its contents.
 *
 * @implements \ArrayAccess<string, mixed>
 */
final class Response implements \ArrayAccess, \Stringable
{
    /**
     * The decoded body, cached after the first decode.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $decoded = null;

    /**
     * The raw body until it is decoded, or kept for good once asString()
     * asked for it first.
     */
    private ?string $raw;

    private bool $keepRaw = false;

    /**
     * The decoded body as objects, cached after the first asObject().
     */
    private ?object $object = null;

    /**
     * The decoded body as an array (empty for an empty body).
     *
     * @var array<array-key, mixed>
     */
    public array $data {
        get => $this->decoded ??= $this->decode();
    }

    /**
     * @param  array<string, list<string>>  $headers  Lower-cased header names.
     * @param  string|null  $sink  File the body was streamed to, instead of $body.
     */
    public function __construct(
        public private(set) int $statusCode,
        public private(set) array $headers = [],
        string $body = '',
        public private(set) string $reason = '',
        public private(set) ?string $sink = null,
    ) {
        $this->raw = $body;
    }

    /**
     * Build a response from a decoded body, for stubs and fakes.
     *
     * @param  array<array-key, mixed>  $body
     * @param  array<string, list<string>>  $headers
     */
    public static function json(array $body, int $statusCode = 200, array $headers = []): self
    {
        return new self(
            $statusCode,
            ['content-type' => ['application/vnd.elasticsearch+json;compatible-with=9'], ...$headers],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        );
    }

    #[\NoDiscard]
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, list<string>>
     */
    #[\NoDiscard]
    public function getHeaders(): array
    {
        return $this->headers;
    }

    #[\NoDiscard]
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /**
     * True for a 2xx status, so `exists`-style HEAD calls read as booleans.
     */
    #[\NoDiscard]
    public function asBool(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function asArray(): array
    {
        return $this->data;
    }

    #[\NoDiscard]
    public function asObject(): object
    {
        return $this->object ??= $this->decodeObject();
    }

    private function decodeObject(): object
    {
        $body = $this->raw ?? ($this->sink === null ? json_encode($this->data, Client::JSON_FLAGS) : $this->asString());

        if ($body === '') {
            return new \stdClass;
        }

        $object = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        return is_object($object) ? $object : (object) ['value' => $object];
    }

    #[\NoDiscard]
    public function asString(): string
    {
        if ($this->sink === null) {
            if ($this->raw !== null) {
                $this->keepRaw = true;

                return $this->raw;
            }

            return json_encode($this->decoded ?? [], Client::JSON_FLAGS);
        }

        $contents = @file_get_contents($this->sink);

        return $contents === false ? '' : $contents;
    }

    public function __toString(): string
    {
        return $this->asString();
    }

    public function __get(string $name): mixed
    {
        return $this->asObject()->{$name} ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->data[$name]);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->data[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new ArrayAccessException('The response is read-only');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new ArrayAccessException('The response is read-only');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(): array
    {
        if ($this->sink !== null) {
            $body = $this->asString();
        } else {
            $body = $this->raw ?? '';

            if (! $this->keepRaw) {
                // Drop our reference before decoding: once the caller's copy
                // goes too, only the decoded array stays in memory.
                $this->raw = null;
            }
        }

        if ($body === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            // Not JSON: keep the bytes so asString() still returns them.
            $this->raw = $body;
            $this->keepRaw = true;

            throw $e;
        }

        unset($body);

        return is_array($decoded) ? $decoded : ['value' => $decoded];
    }
}
