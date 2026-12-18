<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * One page of `CatalogSource::search()`: its items in relevance order,
 * and whether a further page exists.
 */
final readonly class CatalogPage
{
    /**
     * @param  list<CatalogItem>  $items
     */
    public function __construct(
        public array $items,
        public bool $hasMore = false,
    ) {}
}
