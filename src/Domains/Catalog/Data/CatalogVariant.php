<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use Illuminate\Database\Eloquent\Model;
use RefactorCircus\Barker\Data\Money;

/**
 * One purchasable variant of a `CatalogItem`. Immutable.
 *
 * - `price` is the public price; `compareAtPrice` the list price shown
 *   struck through.
 * - A price of 0 is offered only when `isFree` says so; otherwise it is
 *   treated as no price.
 * - `purchasable` is the host model a `PriceProvider` prices, if any.
 */
final readonly class CatalogVariant
{
    /**
     * @param  list<SelectedOption>  $options
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?Money $price = null,
        public ?Money $compareAtPrice = null,
        public bool $isFree = false,
        public array $options = [],
        public ?string $sku = null,
        public ?Model $purchasable = null,
        public ?string $description = null,
    ) {}

    /**
     * The value this variant has for an option, if any.
     */
    public function option(string $name): ?SelectedOption
    {
        foreach ($this->options as $option) {
            if ($option->name === $name) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Whether the variant carries every given selection.
     *
     * @param  list<SelectedOption>  $selected
     */
    public function matches(array $selected): bool
    {
        foreach ($selected as $selection) {
            $option = $this->option($selection->name);

            if ($option === null || ! $option->sameValueAs($selection)) {
                return false;
            }
        }

        return true;
    }
}
