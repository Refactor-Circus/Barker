<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Route;
use RefactorCircus\Barker\Domains\Discovery\Http\Controllers\ProfileController;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Discovery domain: the business profile at `/.well-known/ucp`.
 *
 * The route sits at the host root whatever `routes.prefix` is (RFC 8615),
 * so it skips the package's API route group, and behind `api` only: the
 * profile is public and needs no protocol headers.
 */
final class DiscoveryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->routesAreCached() || ! $this->discoveryEnabled()) {
            return;
        }

        Route::middleware(['api'])
            ->get('/.well-known/ucp', ProfileController::class)
            ->name('barker.profile');
    }

    private function discoveryEnabled(): bool
    {
        $enabled = $this->app->make(Repository::class)->get('barker.discovery.enabled', true);

        if (is_bool($enabled)) {
            return $enabled;
        }

        return is_scalar($enabled) ? (filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true) : true;
    }
}
