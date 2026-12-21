<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use RefactorCircus\Barker\Domains\Catalog\Contracts\AvailabilityProvider;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

/**
 * Nothing is known about availability: variants carry no `availability`.
 */
final class NullAvailabilityProvider implements AvailabilityProvider
{
    public function availability(Buyer $buyer, array $variants): array
    {
        return [];
    }
}
