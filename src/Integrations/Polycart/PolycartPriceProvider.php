<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Integrations\Polycart;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;
use RefactorCircus\Polycart\Domains\Cart\Models\CartModel;
use RefactorCircus\Polycart\Domains\CartType\Services\CartTypeRegistry;
use Throwable;

/**
 * The price provider for `pricing.provider = polycart` (AC 63).
 *
 * Each variant's `purchasable` is priced as a line added to a cart of
 * `polycart.cart_type` would be: by the type's `price()`, which defers to
 * Polycart's bound `PriceResolver`. The cart is never saved; it is owned
 * by the buyer's user and carries the account id in `meta.barker_account`,
 * so a resolver can price for the account.
 *
 * Polycart's minor units are read in `currency`. A variant without a
 * purchasable, or a null price, has no price. Any throwable becomes
 * `PricingUnavailableException`, so the catalog fails closed.
 */
final readonly class PolycartPriceProvider implements PriceProvider
{
    public function __construct(
        private Repository $config,
        private CartTypeRegistry $types,
    ) {}

    public function prices(Buyer $buyer, array $variants): array
    {
        $prices = [];

        foreach ($this->unitPrices($buyer, $variants) as $id => $price) {
            $prices[$id] = $price;
        }

        return $prices;
    }

    public function quantityPrices(Buyer $buyer, array $variants, int $quantity): array
    {
        $prices = [];

        foreach ($this->unitPrices($buyer, $variants) as $id => $price) {
            $prices[$id] = $price === null ? null : new QuantityPrice($quantity, $price);
        }

        return $prices;
    }

    /**
     * The unit price of each variant, keyed by variant id. Polycart's
     * resolver takes no quantity, so the unit price holds at any quantity.
     *
     * @param  list<CatalogVariant>  $variants
     * @return array<string, Money|null>
     *
     * @throws PricingUnavailableException
     */
    private function unitPrices(Buyer $buyer, array $variants): array
    {
        try {
            $cart = $this->cart($buyer);
            $currency = $this->currency();
            $prices = [];

            foreach ($variants as $variant) {
                $minor = $variant->purchasable === null ? null : $cart->cartType()->price($cart, $variant->purchasable, []);
                $prices[$variant->id] = $minor === null ? null : Money::fromMinor($minor, $currency);
            }

            return $prices;
        } catch (Throwable $exception) {
            throw new PricingUnavailableException('Polycart could not price the variants: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * An unsaved cart of `polycart.cart_type`, as the type's own model.
     */
    private function cart(Buyer $buyer): CartModel
    {
        $type = $this->config->get('barker.polycart.cart_type');
        $type = is_string($type) ? trim($type) : '';
        $class = $this->types->model($type) ?? CartModel::class;

        /** @var CartModel $cart */
        $cart = new $class;
        $cart->forceFill(['type' => $type, 'meta' => ['barker_account' => $buyer->accountId]]);

        if ($buyer->user instanceof Model) {
            $cart->owner()->associate($buyer->user);
        }

        return $cart;
    }

    private function currency(): string
    {
        $currency = $this->config->get('barker.currency', 'USD');

        return is_string($currency) && $currency !== '' ? strtoupper($currency) : 'USD';
    }
}
