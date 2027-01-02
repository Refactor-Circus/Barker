<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery;

use Illuminate\Support\Facades\Route;
use RefactorCircus\Barker\Domains\Discovery\Http\Controllers\ProfileController;
use RefactorCircus\Keystone\Features\Features;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Discovery domain: the business profile at `/.well-known/ucp`, while
 * the `discovery` feature is on.
 *
 * The route sits at the host root whatever `routes.prefix` is (RFC 8615),
 * so it skips the package's API route group, and behind `api` only: the
 * profile is public and needs no protocol headers.
 */
final class DiscoveryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $features = $this->app->make(Features::class);

        if ($this->routesAreCached() || ! $features->registers('barker.discovery')) {
            return;
        }

        Route::middleware($features->guard(['api'], ['barker.discovery']))
            ->get('/.well-known/ucp', ProfileController::class)
            ->name('barker.profile');
    }
}
