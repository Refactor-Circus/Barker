<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\URL;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Domains\Identity\Contracts\AgentBinding;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Contracts\IdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\ResolveIdentity;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\Throttle;
use RefactorCircus\Barker\Domains\Identity\Support\BearerChallenge;
use RefactorCircus\Barker\Domains\Identity\Support\ConfigAgentBinding;
use RefactorCircus\Barker\Domains\Identity\Support\GuardIdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Support\NullBuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Support\ScopePolicy;
use RefactorCircus\Barker\Integrations\Guardian\GuardianIdentityResolver;
use RefactorCircus\Barker\Integrations\Guardian\GuardianRegistration;
use RefactorCircus\Barker\Integrations\Roster\RosterBuyerResolver;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Identity domain: bearer tokens to identities (`barker.identity`),
 * scope gating and personalisation (`ScopePolicy`), identity binding, the
 * rate limit (`barker.throttle`), and Barker's place on Guardian's OAuth
 * layer while `guardian.enabled` is on.
 *
 * Every binding is an `*If` default, so a host binding wins. Services that
 * read config are scoped, so long-running workers see each request's.
 */
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scopedIf(IdentityResolver::class, fn (Application $app): IdentityResolver => $this->identityResolver($app));
        $this->app->scopedIf(BuyerResolver::class, fn (Application $app): BuyerResolver => $this->buyerResolver($app));
        $this->app->scopedIf(AgentBinding::class, ConfigAgentBinding::class);
        $this->app->scopedIf(BearerChallenge::class, fn (Application $app): BearerChallenge => new BearerChallenge(
            $app->make(Barker::class),
            $app->make(Repository::class),
            $this->guardianEnabled($app) ? GuardianRegistration::issuer(...) : fn (): string => rtrim(URL::to('/'), '/'),
        ));
        $this->app->scopedIf(ScopePolicy::class);

        // The accepted identity of the current request, set by barker.identity.
        $this->app->scopedIf(ResolveIdentity::ATTRIBUTE, fn (): null => null);
    }

    public function boot(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('barker.identity', ResolveIdentity::class);
        $router->aliasMiddleware('barker.throttle', Throttle::class);

        // Once every provider has booted: Guardian's registries exist from its
        // `booting` callback, and Barker's translations (loaded in the
        // package provider's boot, after the domains') name the resources.
        $this->app->booted(function (Application $app): void {
            if ($this->guardianEnabled($app)) {
                $app->make(GuardianRegistration::class)->register();
            }
        });
    }

    /**
     * `GuardianIdentityResolver` while `guardian.enabled` is on, else
     * `GuardIdentityResolver`.
     */
    private function identityResolver(Application $app): IdentityResolver
    {
        return $this->guardianEnabled($app)
            ? $app->make(GuardianIdentityResolver::class)
            : $app->make(GuardIdentityResolver::class);
    }

    /**
     * `RosterBuyerResolver` while `roster.enabled` is on, else
     * `NullBuyerResolver`.
     */
    private function buyerResolver(Application $app): BuyerResolver
    {
        $enabled = $app->make(Repository::class)->get('barker.roster.enabled', false);

        return (is_bool($enabled) ? $enabled : is_scalar($enabled) && filter_var($enabled, FILTER_VALIDATE_BOOLEAN))
            ? $app->make(RosterBuyerResolver::class)
            : $app->make(NullBuyerResolver::class);
    }

    private function guardianEnabled(Application $app): bool
    {
        $enabled = $app->make(Repository::class)->get('barker.guardian.enabled', true);

        return is_bool($enabled) ? $enabled : filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }
}
