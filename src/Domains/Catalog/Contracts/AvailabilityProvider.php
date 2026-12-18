<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Contracts;

use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Exceptions\AvailabilityUnavailableException;

/**
 * Availability for a linked buyer, in one call per presented page. A
 * throwable answers 503 `availability_unavailable`.
 *
 * Bound to `NullAvailabilityProvider` (nothing known) by default.
 */
interface AvailabilityProvider
{
    /**
     * Availability keyed by variant id; a variant left out is unknown.
     *
     * @param  list<CatalogVariant>  $variants
     * @return array<string, ItemAvailability>
     *
     * @throws AvailabilityUnavailableException
     */
    public function availability(Buyer $buyer, array $variants): array;
}
