<?php

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use Workbench\App\Conformance\ConformanceCatalog;
use Workbench\App\Conformance\ConformanceProfileFetcher;

/**
 * The workbench app. In the `conformance` environments (`bin/conformance`)
 * it serves the conformance catalog and fetches the suite's agent
 * profiles from its local mock server; `conformance-gated` also gates
 * catalog lookup behind a buyer's token, for the identity-linking pass.
 */
class WorkbenchServiceProvider extends ServiceProvider
{
    /**
     * The https host the suite is told its agent profile lives on.
     */
    public const string CONFORMANCE_AGENT_HOST = 'conformance-agent.test';

    /**
     * Where the suite's mock agent serves those profiles (`--mock_agent_port`).
     */
    public const string CONFORMANCE_AGENT_ORIGIN = 'http://127.0.0.1:8285';

    /**
     * Register services.
     */
    public function register(): void
    {
        if (! $this->app->environment('conformance', 'conformance-gated')) {
            return;
        }

        if ($this->app->environment('conformance-gated')) {
            // The identity-linking pass: catalog lookup needs a buyer's token.
            config(['barker.identity_linking.scopes' => ['dev.ucp.shopping.catalog.lookup:read' => []]]);
        }

        $this->app->singleton(CatalogSource::class, fn (): CatalogSource => new ConformanceCatalog(dirname(__DIR__, 2).'/conformance/catalog.json'));
        $this->app->singleton(ProfileFetcher::class, fn (): ProfileFetcher => new ConformanceProfileFetcher(
            self::CONFORMANCE_AGENT_HOST,
            self::CONFORMANCE_AGENT_ORIGIN,
        ));
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
