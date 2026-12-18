<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

/**
 * No user has a buyer account: linked users see public prices until the
 * host binds a `BuyerResolver` (or turns on the Roster integration).
 */
final class NullBuyerResolver implements BuyerResolver
{
    public function resolve(Authenticatable $user): ?Buyer
    {
        return null;
    }
}
