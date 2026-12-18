<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

/**
 * The account a linked user buys for, or null when the user has none
 * (they then see public prices). Bound to `NullBuyerResolver` by default.
 */
interface BuyerResolver
{
    public function resolve(Authenticatable $user): ?Buyer;
}
