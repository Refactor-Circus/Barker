<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Catalog\CatalogServiceProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\AvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogVisibility;
use RefactorCircus\Barker\Domains\Catalog\Contracts\OptionSource;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Extensions\ConfigurationExtension;
use RefactorCircus\Barker\Domains\Catalog\Extensions\InventoryExtension;
use RefactorCircus\Barker\Domains\Catalog\Extensions\PricingExtension;
use RefactorCircus\Barker\Domains\Catalog\Extensions\QuantityPricingExtension;
use RefactorCircus\Barker\Domains\Catalog\Support\AllowAllVisibility;
use RefactorCircus\Barker\Domains\Catalog\Support\NullAvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Support\NullCatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Support\NullOptionSource;
use RefactorCircus\Barker\Domains\Catalog\Support\NullPriceProvider;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;

/**
 * Reload the catalog routes under the config given.
 *
 * @param  array<string, mixed>  $config
 */
function rebootCatalogWith(array $config): void
{
    config($config);
    app(Router::class)->setRoutes(new RouteCollection);

    (new CatalogServiceProvider(app()))->boot();

    app(Router::class)->getRoutes()->refreshNameLookups();
}

function catalogRoute(string $name): ?Route
{
    return app(Router::class)->getRoutes()->getByName($name);
}

function resolvedPriceProvider(): PriceProvider
{
    app()->forgetScopedInstances();

    return app(PriceProvider::class);
}

it('registers the three catalog routes under the prefix with the protocol middleware', function (string $name, string $uri, string $operation) {
    $route = catalogRoute($name);

    expect($route)->not->toBeNull()
        ->and($route?->methods())->toContain('POST')
        ->and($route?->uri())->toBe($uri)
        ->and($route?->gatherMiddleware())->toBe(['barker.http', 'barker.identity', 'barker.throttle', 'barker.negotiate'])
        ->and($route?->defaults[Negotiate::OPERATION] ?? null)->toBe($operation);
})->with([
    'search' => ['barker.catalog.search', 'ucp/catalog/search', 'search_catalog'],
    'lookup' => ['barker.catalog.lookup', 'ucp/catalog/lookup', 'lookup_catalog'],
    'product' => ['barker.catalog.product', 'ucp/catalog/product', 'get_product'],
]);

it('follows routes.prefix', function () {
    rebootCatalogWith(['barker.routes.prefix' => 'agents/ucp']);

    expect(catalogRoute('barker.catalog.search')?->uri())->toBe('agents/ucp/catalog/search')
        ->and(catalogRoute('barker.catalog.product')?->uri())->toBe('agents/ucp/catalog/product');
});

it('registers no catalog route while the catalog or the REST routes are off', function (string $key) {
    rebootCatalogWith([$key => false]);

    expect(catalogRoute('barker.catalog.search'))->toBeNull()
        ->and(catalogRoute('barker.catalog.lookup'))->toBeNull()
        ->and(catalogRoute('barker.catalog.product'))->toBeNull();
})->with(['barker.catalog.enabled', 'barker.routes.enabled']);

it('binds the null defaults', function (string $contract, string $default) {
    expect(app($contract))->toBeInstanceOf($default);
})->with([
    [CatalogSource::class, NullCatalogSource::class],
    [CatalogVisibility::class, AllowAllVisibility::class],
    [PriceProvider::class, NullPriceProvider::class],
    [AvailabilityProvider::class, NullAvailabilityProvider::class],
    [OptionSource::class, NullOptionSource::class],
]);

it('keeps a host binding over its default', function () {
    $source = fakeCatalog();

    (new CatalogServiceProvider(app()))->register();

    expect(app(CatalogSource::class))->toBe($source);
});

it('selects the price provider from pricing.provider', function (mixed $value, string $expected) {
    config(['barker.pricing.provider' => $value]);

    expect(resolvedPriceProvider())->toBeInstanceOf($expected);
})->with([
    'null' => [null, NullPriceProvider::class],
    'the string null' => ['null', NullPriceProvider::class],
    'a class name' => [FakePriceProvider::class, FakePriceProvider::class],
]);

it('refuses an unknown price provider when resolved, naming the key', function (string $value) {
    config(['barker.pricing.provider' => $value]);

    expect(fn () => resolvedPriceProvider())->toThrow(
        fn (InvalidConfigurationException $exception) => expect($exception->key)->toBe('barker.pricing.provider'),
    );
})->with(['polycart', 'magic', stdClass::class]);

it('tags the built-in product extensions', function () {
    $tagged = array_map(fn (object $extension): string => $extension::class, iterator_to_array(app()->tagged(ProductExtension::TAG), false));

    expect($tagged)->toBe([
        PricingExtension::class,
        QuantityPricingExtension::class,
        InventoryExtension::class,
        ConfigurationExtension::class,
    ]);
});
