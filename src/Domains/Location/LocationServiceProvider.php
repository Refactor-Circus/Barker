<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Support\ConfigLocationSource;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Location domain: location search and lookup over REST while
 * `locations.enabled` is on, from the bound `LocationSource` (by default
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
        if ($this->locationsEnabled()) {
            $this->loadApiRoutesFrom(__DIR__.'/routes.php');
        }
    }

    private function locationsEnabled(): bool
    {
        $enabled = $this->app->make(Repository::class)->get('barker.locations.enabled', true);

        if (is_bool($enabled)) {
            return $enabled;
        }

        return is_scalar($enabled) ? (filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true) : true;
    }
}
