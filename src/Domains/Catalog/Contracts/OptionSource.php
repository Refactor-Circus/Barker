<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Contracts;

use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\ConfigurationQuestion;

/**
 * The configuration questions of items that need configuring before they
 * can be ordered (`CatalogItem::$requiresConfiguration`), beyond their
 * variant options. A failing source is reported and the items are marked
 * `unavailable`; it never fails the request.
 *
 * Bound to `NullOptionSource` (no questions) by default.
 */
interface OptionSource
{
    /**
     * @param  list<CatalogItem>  $items
     * @return array<string, list<ConfigurationQuestion>> keyed by item id
     */
    public function questionsFor(array $items): array;
}
