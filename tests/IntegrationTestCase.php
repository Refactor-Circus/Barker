<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Tests;

use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Impex\ImpexServiceProvider;
use RefactorCircus\Polycart\PolycartServiceProvider;
use RefactorCircus\Showroom\ShowroomServiceProvider;

/**
 * Barker with the sibling packages its integrations adapt (Showroom with
 * Impex, Polycart and Roster) booted on their own migrations, as a host
 * that installs them all would run it.
 *
 * Every integration flag starts off, as Barker ships; a test turns on the
 * one it covers with `config()`. Showroom searches through its database
 * engine, and Showroom's and Polycart's own authorization is off.
 */
abstract class IntegrationTestCase extends TestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        $providers = array_values(array_filter(parent::getPackageProviders($app), fn (string $provider): bool => $provider !== BarkerServiceProvider::class));

        return [
            ...$providers,
            ImpexServiceProvider::class,
            ShowroomServiceProvider::class,
            PolycartServiceProvider::class,
            BarkerServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('showroom.search.engine', 'database');
        $app['config']->set('showroom.authorization.enabled', false);
        $app['config']->set('polycart.authorization', ['enabled' => false]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $vendor = dirname(__DIR__).'/vendor/refactor-circus';

        $this->loadMigrationsFrom($vendor.'/impex/database/migrations');
        $this->loadMigrationsFrom($vendor.'/showroom/database/migrations');
        $this->loadMigrationsFrom($vendor.'/polycart/database/migrations');
    }
}
