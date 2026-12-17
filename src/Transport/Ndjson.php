<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Closure;

/**
 * A newline-delimited JSON body (bulk, msearch), written as a stream.
 *
 * Iterating yields the encoded body in chunks of about $chunkSize bytes, so a
 * large bulk body is sent without first building one big string. Each
 * iteration starts over (the source closure runs again), which keeps the
 * body replayable when the transport retries on another node.
 *
 * Lines are arrays or objects (JSON encoded, an empty one as `{}`) or strings
 * (taken as already encoded JSON lines). A single string body is passed through as is.
 *
 * @implements \IteratorAggregate<int, string>
 */
final readonly class Ndjson implements \IteratorAggregate
{
    public const int CHUNK_SIZE = 65536;

    /**
     * The flags elasticsearch-php's serializers use, so bodies stay byte-identical.
     */
    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param  Closure(): iterable<int, string>  $chunks  Produces the encoded body in chunks.
     * @param  int|null  $length  Byte length when known up front (files, strings).
     */
    private function __construct(
        private Closure $chunks,
        public ?int $length = null,
    ) {}

    /**
     * An NDJSON body from lines (arrays, objects or pre-encoded strings), or
     * an already encoded string, or an existing Ndjson (returned as is).
     *
     * @param  self|string|iterable<array-key, mixed>  $body
     */
    public static function from(self|string|iterable $body, int $chunkSize = self::CHUNK_SIZE): self
    {
        if ($body instanceof self) {
            return $body;
        }

        if (is_string($body)) {
            $body = str_ends_with($body, "\n") ? $body : $body."\n";

            return new self(static fn (): iterable => [$body], strlen($body));
        }

        return new self(static function () use ($body, $chunkSize): \Generator {
            $buffer = '';

            foreach ($body as $line) {
                $buffer .= self::line($line);

                if (strlen($buffer) >= $chunkSize) {
                    yield $buffer;
                    $buffer = '';
                }
            }

            if ($buffer !== '') {
                yield $buffer;
            }
        });
    }

    /**
     * An NDJSON body read from a file in $chunkSize reads. With php-fiberio
     * enabled by the app (FiberIo::active()) the reads park only this
     * fiber through FiberIoWaiter; otherwise they block.
     *
     * @throws \InvalidArgumentException when the file is not readable
     */
    public static function fromFile(string $path, int $chunkSize = self::CHUNK_SIZE): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new \InvalidArgumentException("NDJSON file '{$path}' is not readable");
        }

        $size = filesize($path);

        return new self(static function () use ($path, $chunkSize): \Generator {
            $handle = fopen($path, 'rb');

            if ($handle === false) {
                throw new \RuntimeException("Cannot open NDJSON file '{$path}'");
            }

            try {
                while (! feof($handle)) {
                    $chunk = fread($handle, max(1, $chunkSize));

                    if ($chunk === false) {
                        throw new \RuntimeException("Cannot read NDJSON file '{$path}'");
                    }

                    if ($chunk !== '') {
                        yield $chunk;
                    }
                }
            } finally {
                fclose($handle);
            }
        }, $size === false ? null : $size);
    }

    /**
     * Encode lines into one NDJSON string.
     *
     * @param  iterable<array-key, mixed>  $lines
     */
    public static function encode(iterable $lines): string
    {
        return self::from($lines)->toString();
    }

    /**
     * @return \Generator<int, string>
     */
    public function getIterator(): \Generator
    {
        foreach (($this->chunks)() as $chunk) {
            yield $chunk;
        }
    }

    /**
     * The whole body as one string.
     */
    public function toString(): string
    {
        return implode('', iterator_to_array($this->getIterator(), false));
    }

    private static function line(mixed $line): string
    {
        if (is_string($line)) {
            return str_ends_with($line, "\n") ? $line : $line."\n";
        }

        // An empty line is an empty object, as in elasticsearch-php.
        return empty($line) ? "{}\n" : json_encode($line, self::JSON_FLAGS)."\n";
    }
}
