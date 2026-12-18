<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Carbon\CarbonImmutable;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

/**
 * What pricing found for one response, keyed by variant id: the presented
 * price and list price of each priced variant, availability for a linked
 * buyer, and quantity prices. Filled by the `Pricer`, read by the
 * presenter and the extensions.
 */
final class PriceSheet
{
    /**
     * @var array<string, Money>
     */
    public private(set) array $prices = [];

    /**
     * @var array<string, Money>
     */
    public private(set) array $listPrices = [];

    /**
     * @var array<string, ItemAvailability>
     */
    public private(set) array $availability = [];

    /**
     * @var array<int, array<string, QuantityPrice|null>>
     */
    public private(set) array $quantityPrices = [];

    /**
     * @var list<int>
     */
    public private(set) array $failedQuantities = [];

    public function __construct(
        public readonly ?Buyer $buyer,
        public readonly CarbonImmutable $observedAt,
    ) {}

    /**
     * `account` for a linked buyer, else `public`.
     */
    public function basis(): string
    {
        return $this->buyer === null ? ProductContext::BASIS_PUBLIC : ProductContext::BASIS_ACCOUNT;
    }

    public function price(string $variantId, Money $price, ?Money $listPrice = null): void
    {
        $this->prices[$variantId] = $price;

        if ($listPrice !== null) {
            $this->listPrices[$variantId] = $listPrice;
        }
    }

    public function available(string $variantId, ItemAvailability $availability): void
    {
        $this->availability[$variantId] = $availability;
    }

    /**
     * @param  array<string, QuantityPrice|null>  $prices
     */
    public function quantity(int $quantity, array $prices): void
    {
        $this->quantityPrices[$quantity] = $prices;
    }

    public function quantityFailed(int $quantity): void
    {
        $this->failedQuantities[] = $quantity;
    }

    public function priceOf(CatalogVariant $variant): ?Money
    {
        return $this->prices[$variant->id] ?? null;
    }

    public function isPriced(CatalogVariant $variant): bool
    {
        return isset($this->prices[$variant->id]);
    }

    /**
     * Priced, and not known to be unavailable.
     */
    public function isPurchasable(CatalogVariant $variant): bool
    {
        return $this->isPriced($variant) && ($this->availability[$variant->id] ?? null)?->available !== false;
    }
}
