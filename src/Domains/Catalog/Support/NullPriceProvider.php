<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

/**
 * No account prices: a linked buyer sees every item as unpriced (offered
 * through `resolve_pricing`), never public prices in their place.
 */
final class NullPriceProvider implements PriceProvider
{
    public function prices(Buyer $buyer, array $variants): array
    {
        $prices = [];

        foreach ($variants as $variant) {
            $prices[$variant->id] = null;
        }

        return $prices;
    }

    public function quantityPrices(Buyer $buyer, array $variants, int $quantity): array
    {
        $prices = [];

        foreach ($variants as $variant) {
            $prices[$variant->id] = null;
        }

        return $prices;
    }
}
