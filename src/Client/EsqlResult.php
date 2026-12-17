<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Illuminate\Support\Collection;

/**
 * An ES|QL response read as rows: `columns()` gives name => type and
 * `rows()` maps the `values` into associative arrays keyed by column name,
 * for row-oriented and `columnar: true` responses alike. Iterating or
 * counting the result walks those rows.
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
final class EsqlResult implements \Countable, \IteratorAggregate
{
    /**
     * @var Collection<int, array<string, mixed>>|null
     */
    private ?Collection $rows = null;

    public function __construct(private readonly Response $response, private readonly bool $columnar = false) {}

    public function response(): Response
    {
        return $this->response;
    }

    /**
     * The async query id, when the response carries one.
     */
    public function id(): ?string
    {
        $id = $this->response['id'];

        return is_string($id) ? $id : null;
    }

    /**
     * Whether an async query is still running.
     */
    public function isRunning(): bool
    {
        return $this->response['is_running'] === true;
    }

    /**
     * Column name => ES|QL type.
     *
     * @return array<string, string>
     */
    public function columns(): array
    {
        $columns = [];

        foreach ($this->response['columns'] ?? [] as $column) {
            $columns[(string) $column['name']] = (string) $column['type'];
        }

        return $columns;
    }

    /**
     * The rows, each an associative array keyed by column name.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        return $this->rows ??= $this->mapRows();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        return $this->rows()->first();
    }

    /**
     * One column's values.
     *
     * @return Collection<int, mixed>
     */
    public function pluck(string $column): Collection
    {
        return $this->rows()->pluck($column);
    }

    public function count(): int
    {
        return $this->rows()->count();
    }

    /**
     * @return \Traversable<int, array<string, mixed>>
     */
    public function getIterator(): \Traversable
    {
        return $this->rows()->getIterator();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function mapRows(): Collection
    {
        $names = array_keys($this->columns());
        $values = $this->response['values'] ?? [];

        if ($names === [] || $values === []) {
            return new Collection;
        }

        if ($this->columnar) {
            $height = max([0, ...array_map(count(...), $values)]);
            $rows = [];

            for ($i = 0; $i < $height; $i++) {
                $rows[] = array_combine($names, array_map(static fn (array $column): mixed => $column[$i] ?? null, $values));
            }

            return new Collection($rows);
        }

        return new Collection(array_map(static fn (array $row): array => array_combine($names, $row), $values));
    }
}
