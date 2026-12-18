<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Contracts;

use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;

/**
 * Where the catalog's products come from. Barker applies visibility,
 * pricing and filters itself, so a source returns every candidate it
 * would show anyone, in relevance order. Any throwable it raises answers
 * 503 `catalog_unavailable`.
 *
 * Bound to `NullCatalogSource` (an empty catalog) by default.
 */
interface CatalogSource
{
    /**
     * One page of candidates for the search, in relevance order. Pages
     * are 1-based and `$perPage` rows long; `hasMore` says whether a
     * further page exists.
     */
    public function search(SearchCatalogData $query, int $page, int $perPage): CatalogPage;

    /**
     * Resolve identifiers (product id, variant id, SKU or a superseded
     * alias) in one call. Every input is a key of the result: its
     * resolution, or null when nothing matches.
     *
     * @param  list<string>  $ids
     * @return array<string, ResolvedInput|null>
     */
    public function resolve(array $ids): array;
}
