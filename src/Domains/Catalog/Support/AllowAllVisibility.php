<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogVisibility;

/**
 * Every item is visible to every caller.
 */
final class AllowAllVisibility implements CatalogVisibility
{
    public function visible(array $items, ?Authenticatable $user): array
    {
        return $items;
    }
}
