<?php

declare(strict_types=1);

namespace RefactorCircus\Barker;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use RefactorCircus\Barker\Domains\Agent\AgentServiceProvider;
use RefactorCircus\Barker\Domains\Catalog\CatalogServiceProvider;
use RefactorCircus\Barker\Domains\Discovery\DiscoveryServiceProvider;
use RefactorCircus\Barker\Domains\Identity\IdentityServiceProvider;
use RefactorCircus\Barker\Domains\Location\LocationServiceProvider;
use RefactorCircus\Barker\Domains\Signing\SigningServiceProvider;
use RefactorCircus\Barker\Http\Middleware\ProtocolHttp;
use RefactorCircus\Barker\Mcp\Adapter\McpEndpoint;
use RefactorCircus\Barker\Mcp\McpExchange;
use RefactorCircus\Barker\Support\ConfigValidator;
use RefactorCircus\Keystone\Features\Features;
use RefactorCircus\Keystone\Packages\Package;
use RefactorCircus\Keystone\Support\PackageServiceProvider;

class BarkerServiceProvider extends PackageServiceProvider
{
    /**
     * The domain providers, one per domain, in dependency order.
     *
     * @var list<class-string<ServiceProvider>>
     */
    public const array DOMAINS = [
        SigningServiceProvider::class,
        IdentityServiceProvider::class,
        AgentServiceProvider::class,
        DiscoveryServiceProvider::class,
        CatalogServiceProvider::class,
        LocationServiceProvider::class,
    ];

    /**
     * Barker serves a public protocol surface: it has no policies or
     * abilities, so Keystone's authorization switch does not apply. It
     * names no MCP server: Barker serves its UCP MCP endpoint itself
     * (`registerMcp()`), so Keystone neither routes it nor extends it
     * through `McpHooks`.
     *
     * Every feature is `everyone: true`: the callers are outside agents, not
     * signed-in users, and the profile advertises the same surfaces to all of
     * them.
     */
    protected function definition(): Package
    {
        return Package::make('barker', __NAMESPACE__)
            ->label('Barker')
            ->authorization(false)
            ->feature('api', config: 'routes.enabled', default: true, everyone: true)
            ->feature('mcp', config: 'mcp.web.enabled', default: true, everyone: true)
            ->feature('discovery', config: 'discovery.enabled', default: true, everyone: true)
            ->feature('catalog', config: 'catalog.enabled', default: true, everyone: true)
            ->feature('locations', config: 'locations.enabled', default: true, everyone: true)
            ->feature('identity-linking', config: 'identity_linking.enabled', default: true, everyone: true)
            ->feature('price-disclosure', config: 'catalog.public_price_disclosure.enabled', default: false, everyone: true)
            ->feature('pricing', config: 'extensions.pricing.enabled', default: true, everyone: true)
            ->feature('quantity-pricing', config: 'extensions.quantity_pricing.enabled', default: false, everyone: true)
            ->feature('inventory', config: 'extensions.inventory.enabled', default: false, everyone: true)
            ->feature('configuration', config: 'extensions.configuration.enabled', default: false, everyone: true)
            ->feature('keen', config: 'audit.enabled', default: true, everyone: true)
            ->feature('spotlight', config: 'spotlight.enabled', default: true, everyone: true);
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/barker.php', 'barker');

        $this->registerPackage();

        // Domain providers boot before this one; load translations now so their boot() can translate.
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'barker');

        foreach (self::DOMAINS as $domain) {
            $this->app->register($domain);
        }

        $this->app->singleton(Barker::class);
        $this->app->scoped(McpExchange::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->validateConfig();

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('barker.http', ProtocolHttp::class);

        $this->registerMcp($router);

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/barker.php' => config_path('barker.php'),
        ], ['barker', 'barker-config']);

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/barker'),
        ], ['barker', 'barker-lang']);
    }

    /**
     * The UCP MCP endpoint at `mcp.web.route`, while the `mcp` feature is
     * on: `POST` with `mcp.web.middleware`, and `GET`/`DELETE` answering
     * 405 (MCP Streamable HTTP). Registered with the router directly, not
     * through laravel/mcp's `Mcp::web()`, so none of laravel/mcp's route
     * middleware (such as its `WWW-Authenticate` header, which would
     * replace the challenge `barker.identity` answers with) attaches.
     */
    private function registerMcp(Router $router): void
    {
        $features = $this->app->make(Features::class);

        if (! $features->registers('barker.mcp')) {
            return;
        }

        $config = $this->app->make(Repository::class);
        $route = $config->get('barker.mcp.web.route', 'ucp/mcp');
        $route = trim(is_string($route) ? $route : 'ucp/mcp', '/');
        $middleware = $config->get('barker.mcp.web.middleware', []);

        $router->post($route, McpEndpoint::class)
            ->middleware($features->guard(is_array($middleware) ? array_filter($middleware, is_string(...)) : [], ['barker.mcp']))
            ->name('barker.mcp');

        $router->get($route, [McpEndpoint::class, 'methodNotAllowed'])
            ->middleware($features->guard([], ['barker.mcp']))
            ->name('barker.mcp.get');
        $router->delete($route, [McpEndpoint::class, 'methodNotAllowed'])
            ->middleware($features->guard([], ['barker.mcp']))
            ->name('barker.mcp.delete');
    }

    /**
     * Fail fast on a config Barker cannot serve a conformant surface with.
     */
    private function validateConfig(): void
    {
        (new ConfigValidator(
            $this->app->make(Repository::class),
            $this->app->make(Barker::class),
            $this->app->environment('production'),
        ))->validate();
    }
}
