<?php

declare(strict_types=1);

namespace RefactorCircus\Barker;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use RefactorCircus\Barker\Domains\Agent\AgentServiceProvider;
use RefactorCircus\Barker\Domains\Catalog\CatalogServiceProvider;
use RefactorCircus\Barker\Domains\Discovery\DiscoveryServiceProvider;
use RefactorCircus\Barker\Domains\Identity\IdentityServiceProvider;
use RefactorCircus\Barker\Domains\Location\LocationServiceProvider;
use RefactorCircus\Barker\Domains\Signing\SigningServiceProvider;
use RefactorCircus\Barker\Http\Middleware\McpStatus;
use RefactorCircus\Barker\Http\Middleware\ProtocolHttp;
use RefactorCircus\Barker\Mcp\BarkerServer;
use RefactorCircus\Barker\Support\ConfigValidator;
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
     * abilities, so Keystone's authorization switch does not apply.
     */
    protected function definition(): Package
    {
        return Package::make('barker', __NAMESPACE__)
            ->label('Barker')
            ->server(BarkerServer::class)
            ->authorization(false);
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->validateConfig();

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('barker.http', ProtocolHttp::class);
        $router->aliasMiddleware('barker.mcp-status', McpStatus::class);

        $this->registerMcp();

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
     * Serve `BarkerServer` per the `mcp` config key. laravel/mcp's
     * `AddWwwAuthenticateHeader` is taken off the web route: it would
     * replace the `WWW-Authenticate` challenge `barker.identity` and the
     * scope gate answer a 401 with (`realm="{issuer}"`) by its own.
     */
    private function registerMcp(): void
    {
        $this->registerMcpServer();

        $route = $this->app->make(Repository::class)->get('barker.mcp.web.route', 'ucp/mcp');

        if (is_string($route) && class_exists(Mcp::class)) {
            Mcp::getWebServer(trim($route, '/'))?->withoutMiddleware(AddWwwAuthenticateHeader::class);
        }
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
