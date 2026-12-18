<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Contracts;

use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;

/**
 * Account prices for a linked buyer. Pricing fails closed: a throwable
 * from `prices()` answers 503 `pricing_unavailable`, never public prices.
 *
 * Selected by `pricing.provider`; `NullPriceProvider` by default.
 */
interface PriceProvider
{
    /**
     * The buyer's price of each variant, keyed by variant id, in one call
     * per presented page. Null (or a missing key) means no price for this
     * buyer: the item is offered through `resolve_pricing` instead.
     *
     * @param  list<CatalogVariant>  $variants
     * @return array<string, Money|null>
     *
     * @throws PricingUnavailableException when prices cannot be had right now
     */
    public function prices(Buyer $buyer, array $variants): array;

    /**
     * The buyer's unit price of each variant at one quantity, keyed by
     * variant id. A throwable marks that quantity temporarily unavailable;
     * null means no price at that quantity.
     *
     * @param  list<CatalogVariant>  $variants
     * @return array<string, QuantityPrice|null>
     */
    public function quantityPrices(Buyer $buyer, array $variants, int $quantity): array;
}
