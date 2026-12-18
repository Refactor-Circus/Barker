<?php

declare(strict_types=1);

use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Support\NullCatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Support\NullPriceProvider;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Support\NullBuyerResolver;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;
use RefactorCircus\Barker\Integrations\Polycart\PolycartPriceProvider;
use RefactorCircus\Barker\Integrations\Roster\RosterBuyerResolver;
use RefactorCircus\Barker\Integrations\Showroom\ShowroomCatalogSource;

/**
 * The contract as bound under the config given.
 *
 * @param  array<string, mixed>  $config
 * @param  class-string  $contract
 */
function integrationResolvedUnder(array $config, string $contract): object
{
    config($config);
    app()->forgetScopedInstances();

    return app($contract);
}

it('binds each integration while its flag is on, and the null default while it is off', function (array $config, string $contract, string $expected) {
    expect(integrationResolvedUnder($config, $contract))->toBeInstanceOf($expected);
})->with([
    'showroom on' => [['barker.showroom.enabled' => true], CatalogSource::class, ShowroomCatalogSource::class],
    'showroom on, as a string' => [['barker.showroom.enabled' => 'true'], CatalogSource::class, ShowroomCatalogSource::class],
    'showroom off' => [['barker.showroom.enabled' => false], CatalogSource::class, NullCatalogSource::class],
    'polycart selected and on' => [['barker.pricing.provider' => 'polycart', 'barker.polycart.enabled' => true], PriceProvider::class, PolycartPriceProvider::class],
    'polycart on but not selected' => [['barker.pricing.provider' => null, 'barker.polycart.enabled' => true], PriceProvider::class, NullPriceProvider::class],
    'roster on' => [['barker.roster.enabled' => true], BuyerResolver::class, RosterBuyerResolver::class],
    'roster off' => [['barker.roster.enabled' => false], BuyerResolver::class, NullBuyerResolver::class],
]);

it('refuses the polycart provider while polycart is off, naming the key', function () {
    expect(fn () => integrationResolvedUnder(['barker.pricing.provider' => 'polycart', 'barker.polycart.enabled' => false], PriceProvider::class))
        ->toThrow(fn (InvalidConfigurationException $exception) => expect($exception->key)->toBe('barker.pricing.provider'));
});

it('fails at boot, naming the key, when an integration is on without its settings', function (array $config, string $key) {
    config($config);

    expect(fn () => (new BarkerServiceProvider(app()))->boot())
        ->toThrow(fn (InvalidConfigurationException $exception) => expect($exception->key)->toBe($key));
})->with([
    'showroom' => [['barker.showroom.enabled' => true, 'barker.showroom.attributes.title' => 'name'], 'barker.showroom.attributes.price'],
    'polycart' => [['barker.polycart.enabled' => true, 'barker.polycart.cart_type' => null], 'barker.polycart.cart_type'],
    'roster' => [['barker.roster.enabled' => true, 'barker.roster.source' => ''], 'barker.roster.source'],
]);
