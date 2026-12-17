<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Laravel\Exceptions;

use Fledge\Elasticsearch\Client\Exceptions\ElasticsearchException;
use Fledge\Elasticsearch\Client\Response;

/**
 * A bulk insert that Elasticsearch accepted with item errors (`errors: true`).
 * The message lists the first ten failed items as `<id>: [<type>] <reason>`;
 * the code is 409 when any item hit a version conflict, otherwise 400.
 *
 * Ported from pdphilip/elasticsearch (MIT, Peter David Philip).
 */
final class BulkInsertQueryException extends \RuntimeException implements ElasticsearchException
{
    private const int ERROR_LIMIT = 10;

    public function __construct(public readonly Response $response)
    {
        $items = $response->asArray()['items'] ?? [];
        $items = is_array($items) ? array_values(array_filter($items, is_array(...))) : [];

        parent::__construct(self::formatMessage($items), self::inferStatusCode($items));
    }

    public function getResponse(): Response
    {
        return $this->response;
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     */
    private static function formatMessage(array $items): string
    {
        $failed = [];

        foreach ($items as $item) {
            $result = self::result($item);

            if (! empty($result['error'])) {
                $failed[] = $result;
            }
        }

        $lines = ['Bulk Insert Errors (Showing '.min(count($failed), self::ERROR_LIMIT).' of '.count($items).'):'];

        foreach (array_slice($failed, 0, self::ERROR_LIMIT) as $result) {
            $error = is_array($result['error']) ? $result['error'] : [];
            $lines[] = sprintf(
                '%s: [%s] %s',
                self::text($result['_id'] ?? null, 'unknown'),
                self::text($error['type'] ?? null, 'error'),
                self::text($error['reason'] ?? null, 'unknown error'),
            );
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     */
    private static function inferStatusCode(array $items): int
    {
        $conflict = array_any($items, static function (array $item): bool {
            $error = self::result($item)['error'] ?? null;

            return is_array($error) && ($error['type'] ?? '') === 'version_conflict_engine_exception';
        });

        return $conflict ? 409 : 400;
    }

    /**
     * The result of one bulk item, keyed by its action (`index`, `create`, ...).
     *
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed>
     */
    private static function result(array $item): array
    {
        $result = $item[array_key_first($item) ?? 'index'] ?? null;

        return is_array($result) ? $result : [];
    }

    private static function text(mixed $value, string $default): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }
}
