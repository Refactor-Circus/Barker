<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location;

use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Support\ConfigLocationSource;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Location domain: location search and lookup over REST while the
 * `locations` feature is on, from the bound `LocationSource` (by default
 * `ConfigLocationSource`, a host binding wins).
 *
 * `ConfigLocationSource` reads config on every call and keeps only its
 * parse of the current value, so it is safe as a singleton under Octane.
 */
final class LocationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singletonIf(LocationSource::class, ConfigLocationSource::class);
    }

    public function boot(): void
    {
        $this->loadFeatureRoutesFrom('locations', __DIR__.'/routes.php');
    }
}
