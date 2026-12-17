<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Query;

/**
 * One kNN search: the top-level `knn` option or a `knn` retriever. The query
 * vector is given as is, or built at search time from $text by the
 * $inferenceId endpoint (`query_vector_builder.text_embedding`).
 */
final readonly class Knn
{
    /**
     * @param  list<float|int>|null  $vector
     *
     * @throws \InvalidArgumentException without a vector or an inferenceId/text pair, with both, or with k below 1
     */
    public function __construct(
        public string $field,
        public ?array $vector,
        public int $k = 10,
        public ?int $candidates = null,
        public ?float $similarity = null,
        public ?Builder $filter = null,
        public ?float $boost = null,
        public ?string $inferenceId = null,
        public ?string $text = null,
    ) {
        $builds = $inferenceId !== null || $text !== null;

        if ($vector !== null && $builds) {
            throw new \InvalidArgumentException('Give knn() either a vector or an inferenceId and text, not both.');
        }

        if ($vector === null && ($inferenceId === null || $text === null)) {
            throw new \InvalidArgumentException('knn() needs a vector, or an inferenceId and text to build one.');
        }

        if ($k < 1) {
            throw new \InvalidArgumentException('knn() needs k of at least 1.');
        }
    }

    /**
     * A Knn whose $filter closure fills a fresh builder from $query.
     *
     * @param  list<float|int>|null  $vector
     * @param  (\Closure(Builder): mixed)|null  $filter
     */
    public static function make(
        Builder $query,
        string $field,
        ?array $vector,
        int $k,
        ?int $candidates,
        ?float $similarity,
        ?\Closure $filter,
        ?float $boost,
        ?string $inferenceId,
        ?string $text,
    ): self {
        $filterQuery = null;

        if ($filter !== null) {
            $filterQuery = $query->forNestedWhere();
            assert($filterQuery instanceof Builder);
            $filter($filterQuery);
        }

        return new self($field, $vector, $k, $candidates, $similarity, $filterQuery, $boost, $inferenceId, $text);
    }
}
