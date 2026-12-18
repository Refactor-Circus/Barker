<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;
use RefactorCircus\Barker\Integrations\Polycart\PolycartPriceProvider;
use RefactorCircus\Polycart\Domains\Cart\Models\CartModel;
use RefactorCircus\Polycart\Domains\CartLine\Contracts\PriceResolver;
use Workbench\App\Models\User;

/**
 * Polycart's resolver, answering from a map of purchasable key => minor
 * units (or a throwable), and keeping every cart it was asked about.
 */
final class IntegrationPriceResolver implements PriceResolver
{
    /**
     * @var list<CartModel>
     */
    public array $carts = [];

    /**
     * @param  array<int|string, int|Throwable|null>  $prices
     */
    public function __construct(public array $prices = []) {}

    public function price(CartModel $cart, Model $purchasable, array $options): ?int
    {
        $this->carts[] = $cart;
        $price = $this->prices[$purchasable->getKey()] ?? null;

        if ($price instanceof Throwable) {
            throw $price;
        }

        return $price;
    }
}

/**
 * @param  array<int|string, int|Throwable|null>  $prices
 */
function integrationPriceResolver(array $prices): IntegrationPriceResolver
{
    $resolver = new IntegrationPriceResolver($prices);
    app()->instance(PriceResolver::class, $resolver);

    return $resolver;
}

function integrationPolycartProvider(): PolycartPriceProvider
{
    config(['barker.pricing.provider' => 'polycart', 'barker.polycart.enabled' => true, 'barker.polycart.cart_type' => 'cart']);
    app()->forgetScopedInstances();

    $provider = app(PriceProvider::class);

    return $provider instanceof PolycartPriceProvider ? $provider : throw new LogicException('Polycart is not the price provider.');
}

function integrationPurchasable(int $id): User
{
    return (new User)->forceFill(['id' => $id]);
}

function integrationBuyer(): Buyer
{
    return new Buyer('ACME-1', integrationPurchasable(42));
}

it('prices each purchasable through Polycart, in the configured currency', function () {
    integrationPriceResolver([1 => 1250, 2 => null]);

    $prices = integrationPolycartProvider()->prices(integrationBuyer(), [
        new CatalogVariant('v1', 'One', purchasable: integrationPurchasable(1)),
        new CatalogVariant('v2', 'Two', purchasable: integrationPurchasable(2)),
        new CatalogVariant('v3', 'Three'),
    ]);

    expect(array_keys($prices))->toBe(['v1', 'v2', 'v3'])
        ->and($prices['v1']?->toArray())->toBe(['amount' => 1250, 'currency' => 'USD'])
        ->and($prices['v2'])->toBeNull()
        ->and($prices['v3'])->toBeNull();
});

it('prices with an unsaved cart of the configured type, owned by the buyer', function () {
    $resolver = integrationPriceResolver([1 => 500]);

    integrationPolycartProvider()->prices(integrationBuyer(), [new CatalogVariant('v1', 'One', purchasable: integrationPurchasable(1))]);

    $cart = $resolver->carts[0] ?? null;

    expect($resolver->carts)->toHaveCount(1)
        ->and($cart?->exists)->toBeFalse()
        ->and($cart?->type)->toBe('cart')
        ->and($cart?->owner_id)->toBe(42)
        ->and($cart?->meta)->toBe(['barker_account' => 'ACME-1'])
        ->and(CartModel::query()->count())->toBe(0);
});

it('gives the unit price at any quantity', function () {
    integrationPriceResolver([1 => 999]);

    $prices = integrationPolycartProvider()->quantityPrices(integrationBuyer(), [
        new CatalogVariant('v1', 'One', purchasable: integrationPurchasable(1)),
        new CatalogVariant('v2', 'Two'),
    ], 3);

    expect($prices['v1'])->toBeInstanceOf(QuantityPrice::class)
        ->and($prices['v1']?->quantity)->toBe(3)
        ->and($prices['v1']?->unitPrice->toArray())->toBe(['amount' => 999, 'currency' => 'USD'])
        ->and($prices['v2'])->toBeNull();
});

it('fails closed when Polycart throws', function (string $method) {
    $failure = new RuntimeException('ERP down');
    integrationPriceResolver([1 => $failure]);
    $provider = integrationPolycartProvider();
    $variants = [new CatalogVariant('v1', 'One', purchasable: integrationPurchasable(1))];

    expect(fn () => $method === 'prices' ? $provider->prices(integrationBuyer(), $variants) : $provider->quantityPrices(integrationBuyer(), $variants, 2))
        ->toThrow(fn (PricingUnavailableException $exception) => expect($exception->getPrevious())->toBe($failure));
})->with(['prices', 'quantityPrices']);

it('fails closed on an unknown cart type', function () {
    integrationPriceResolver([1 => 100]);
    $provider = integrationPolycartProvider();
    config(['barker.polycart.cart_type' => 'nope']);

    expect(fn () => $provider->prices(integrationBuyer(), [new CatalogVariant('v1', 'One', purchasable: integrationPurchasable(1))]))
        ->toThrow(PricingUnavailableException::class);
});
