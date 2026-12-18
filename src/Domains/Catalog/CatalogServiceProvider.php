<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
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
use RefactorCircus\Barker\Domains\Catalog\Http\Controllers\CatalogController;
use RefactorCircus\Barker\Domains\Catalog\Support\AllowAllVisibility;
use RefactorCircus\Barker\Domains\Catalog\Support\NullAvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Support\NullCatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Support\NullOptionSource;
use RefactorCircus\Barker\Domains\Catalog\Support\NullPriceProvider;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;
use RefactorCircus\Barker\Integrations\Polycart\PolycartPriceProvider;
use RefactorCircus\Barker\Integrations\Showroom\ShowroomCatalogSource;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Catalog domain: search, lookup and product detail over the host's
 * catalog, priced for the caller and failing closed.
 *
 * Every contract is a scoped `*If` default, so a host binding wins and
 * long-running workers see each request's state. The built-in product
 * extensions are always tagged `barker.product_extension`; each one acts
 * only while its `extensions.*.enabled` flag is on, read per request.
 *
 * The routes load under `routes.prefix` with `routes.middleware` while
 * `routes.enabled` and `catalog.enabled` are on.
 */
final class CatalogServiceProvider extends ServiceProvider
{
    /**
     * The built-in product extensions, in the order they run.
     *
     * @var list<class-string<ProductExtension>>
     */
    public const array EXTENSIONS = [
        PricingExtension::class,
        QuantityPricingExtension::class,
        InventoryExtension::class,
        ConfigurationExtension::class,
    ];

    public function register(): void
    {
        $this->app->scopedIf(CatalogSource::class, fn (Application $app): CatalogSource => $this->catalogSource($app));
        $this->app->scopedIf(PriceProvider::class, fn (Application $app): PriceProvider => $this->priceProvider($app));
        $this->app->scopedIf(CatalogVisibility::class, AllowAllVisibility::class);
        $this->app->scopedIf(AvailabilityProvider::class, NullAvailabilityProvider::class);
        $this->app->scopedIf(OptionSource::class, NullOptionSource::class);

        $this->app->tag(self::EXTENSIONS, ProductExtension::TAG);
    }

    public function boot(): void
    {
        if (! $this->catalogEnabled()) {
            return;
        }

        $this->loadApiRoutesFrom(function (): void {
            Route::post('catalog/search', [CatalogController::class, 'search'])
                ->name('catalog.search')
                ->defaults(Negotiate::OPERATION, Operation::SearchCatalog->value);

            Route::post('catalog/lookup', [CatalogController::class, 'lookup'])
                ->name('catalog.lookup')
                ->defaults(Negotiate::OPERATION, Operation::LookupCatalog->value);

            Route::post('catalog/product', [CatalogController::class, 'product'])
                ->name('catalog.product')
                ->defaults(Negotiate::OPERATION, Operation::GetProduct->value);
        });
    }

    /**
     * The catalog source selector: `ShowroomCatalogSource` while
     * `showroom.enabled` is on, else `NullCatalogSource`.
     */
    private function catalogSource(Application $app): CatalogSource
    {
        return $this->flag($app, 'barker.showroom.enabled')
            ? $app->make(ShowroomCatalogSource::class)
            : $app->make(NullCatalogSource::class);
    }

    /**
     * The price provider selector, `pricing.provider`: `null` (default)
     * for `NullPriceProvider`, `polycart` for `PolycartPriceProvider`
     * (which needs `polycart.enabled`), or a class implementing
     * `PriceProvider`.
     *
     * @throws InvalidConfigurationException on any other value
     */
    private function priceProvider(Application $app): PriceProvider
    {
        $provider = $app->make(Repository::class)->get('barker.pricing.provider');

        if ($provider === null || $provider === '' || $provider === 'null') {
            return $app->make(NullPriceProvider::class);
        }

        if ($provider === 'polycart') {
            if (! $this->flag($app, 'barker.polycart.enabled')) {
                throw InvalidConfigurationException::forKey('barker.pricing.provider', 'the polycart provider needs barker.polycart.enabled.');
            }

            return $app->make(PolycartPriceProvider::class);
        }

        if (is_string($provider) && class_exists($provider) && is_subclass_of($provider, PriceProvider::class)) {
            $instance = $app->make($provider);

            if ($instance instanceof PriceProvider) {
                return $instance;
            }
        }

        throw InvalidConfigurationException::forKey(
            'barker.pricing.provider',
            'use null, polycart or the class name of a '.PriceProvider::class.'.',
        );
    }

    private function flag(Application $app, string $key): bool
    {
        $enabled = $app->make(Repository::class)->get($key, false);

        if (is_bool($enabled)) {
            return $enabled;
        }

        return is_scalar($enabled) && filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
    }

    private function catalogEnabled(): bool
    {
        $enabled = $this->app->make(Repository::class)->get('barker.catalog.enabled', true);

        if (is_bool($enabled)) {
            return $enabled;
        }

        return is_scalar($enabled) ? (filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true) : true;
    }
}
