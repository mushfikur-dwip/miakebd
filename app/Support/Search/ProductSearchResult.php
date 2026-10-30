<?php

namespace App\Support\Search;

/**
 * One answered search: the product ids closest first, how close each one
 * was, and whether the engine had to guess.
 *
 * $ranks is a dense rank from 0 over $ids - products with the same score
 * share a rank - so a caller can tell "these three are equally close" from
 * "this one is closer", without being handed the raw scores, which only
 * mean anything relative to the same search.
 */
final class ProductSearchResult
{
    /**
     * @param  list<int>  $ids  closest first, at most ProductSearch::MAX_RESULTS
     * @param  array<int, int>  $ranks  product id => dense rank from 0
     * @param  string  $match  a SearchMatch constant
     */
    public function __construct(
        public readonly string $term,
        public readonly string $normalized,
        public readonly array $ids,
        public readonly array $ranks,
        public readonly string $match,
    ) {
    }

    public function count(): int
    {
        return count($this->ids);
    }
}
