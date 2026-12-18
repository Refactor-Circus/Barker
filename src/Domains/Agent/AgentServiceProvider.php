<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent;

use Illuminate\Routing\Router;
use RefactorCircus\Barker\Domains\Agent\Contracts\HostResolver;
use RefactorCircus\Barker\Domains\Agent\Contracts\PlatformRegistry;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Agent\Support\ConfigPlatformRegistry;
use RefactorCircus\Barker\Domains\Agent\Support\DiscoveryBudget;
use RefactorCircus\Barker\Domains\Agent\Support\DnsHostResolver;
use RefactorCircus\Barker\Domains\Agent\Support\Negotiator;
use RefactorCircus\Barker\Domains\Agent\Support\ProfileCache;
use RefactorCircus\Barker\Domains\Agent\Support\SafeProfileFetcher;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Agent domain: who the calling platform is and what it can do. It
 * fetches platform profiles safely, caches them within a fixed discovery
 * budget, and negotiates version, signatures, identity binding and
 * capabilities (`barker.negotiate`).
 *
 * Every binding is an `*If` default, so a host binding wins. The services
 * read config on each call, so they are safe as singletons under Octane;
 * the negotiated request lives in scoped instances.
 */
final class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singletonIf(HostResolver::class, DnsHostResolver::class);
        $this->app->singletonIf(ProfileFetcher::class, SafeProfileFetcher::class);
        $this->app->singletonIf(PlatformRegistry::class, ConfigPlatformRegistry::class);
        $this->app->singletonIf(ProfileCache::class);
        $this->app->singletonIf(DiscoveryBudget::class);

        // The negotiated request and its platform, set by barker.negotiate (or MCP's tools/call).
        $this->app->scopedIf(Negotiator::NEGOTIATED, fn (): null => null);
        $this->app->scopedIf(Negotiator::PLATFORM, fn (): null => null);
    }

    public function boot(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('barker.negotiate', Negotiate::class);
    }
}
