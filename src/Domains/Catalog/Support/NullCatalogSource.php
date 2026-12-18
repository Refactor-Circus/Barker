<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;

/**
 * An empty catalog: what Barker serves until a source is bound.
 */
final class NullCatalogSource implements CatalogSource
{
    public function search(SearchCatalogData $query, int $page, int $perPage): CatalogPage
    {
        return new CatalogPage([]);
    }

    public function resolve(array $ids): array
    {
        return array_fill_keys($ids, null);
    }
}
