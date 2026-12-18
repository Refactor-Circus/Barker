<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;

/**
 * Which items a caller may see. Refused items are dropped silently:
 * search fills the gap, and lookup and product never reveal them.
 *
 * Bound to `AllowAllVisibility` by default.
 */
interface CatalogVisibility
{
    /**
     * The items the user (null for a public caller) may see, in order.
     *
     * @param  list<CatalogItem>  $items
     * @return list<CatalogItem>
     */
    public function visible(array $items, ?Authenticatable $user): array;
}
