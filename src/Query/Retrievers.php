<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Query;

/**
 * The retrievers of a hybrid search, as Builder::hybrid() hands them to its
 * callback: standard() and knn() add a retriever, rrf() (the default with
 * more than one) or linear() choose how their results are fused. A single
 * retriever without a fusion is searched as is.
 */
final class Retrievers
{
    /**
     * Normalizers linear() accepts.
     */
    public const array NORMALIZERS = ['none', 'minmax', 'l2_norm'];

    /**
     * The retrievers in order: a Builder for standard(), a Knn for knn().
     *
     * @var list<Builder|Knn>
     */
    public private(set) array $retrievers = [];

    /**
     * `rrf`, `linear`, or null for rrf when there is more than one retriever.
     */
    public private(set) ?string $fusion = null;

    public private(set) ?int $rankWindowSize = null;

    public private(set) ?int $rankConstant = null;

    /**
     * linear() weights by retriever position; missing ones weigh 1.0.
     *
     * @var array<int, float|int>
     */
    public private(set) array $weights = [];

    public private(set) ?string $normalizer = null;

    public function __construct(private readonly Builder $query) {}

    /**
     * A standard retriever; $callback gets a fresh builder for its wheres.
     *
     * @param  \Closure(Builder): mixed  $callback
     */
    public function standard(\Closure $callback): static
    {
        $query = $this->query->forNestedWhere();
        assert($query instanceof Builder);
        $callback($query);

        $this->retrievers[] = $query;

        return $this;
    }

    /**
     * A knn retriever, with a vector or an inferenceId/text pair to build one.
     *
     * @param  list<float|int>|null  $vector
     * @param  (\Closure(Builder): mixed)|null  $filter
     */
    public function knn(
        string $field,
        ?array $vector = null,
        int $k = 10,
        ?int $candidates = null,
        ?float $similarity = null,
        ?\Closure $filter = null,
        ?string $inferenceId = null,
        ?string $text = null,
    ): static {
        $this->retrievers[] = Knn::make($this->query, $field, $vector, $k, $candidates, $similarity, $filter, null, $inferenceId, $text);

        return $this;
    }

    /**
     * Fuse with reciprocal rank fusion (the default).
     */
    public function rrf(?int $rankWindowSize = null, ?int $rankConstant = null): static
    {
        $this->fusion = 'rrf';
        $this->rankWindowSize = $rankWindowSize;
        $this->rankConstant = $rankConstant;

        return $this;
    }

    /**
     * Fuse by weighted score, each retriever's scores normalized first.
     *
     * @param  array<int, float|int>  $weights  By retriever position.
     *
     * @throws \InvalidArgumentException for an unknown normalizer
     */
    public function linear(array $weights = [], ?string $normalizer = 'minmax', ?int $rankWindowSize = null): static
    {
        if ($normalizer !== null && ! in_array($normalizer, self::NORMALIZERS, true)) {
            throw new \InvalidArgumentException("{$normalizer} is an invalid normalizer, valid normalizers are: ".implode(', ', self::NORMALIZERS));
        }

        $this->fusion = 'linear';
        $this->weights = $weights;
        $this->normalizer = $normalizer;
        $this->rankWindowSize = $rankWindowSize;
        $this->rankConstant = null;

        return $this;
    }
}
