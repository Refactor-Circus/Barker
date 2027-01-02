<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Tests;

use Laravel\Pennant\PennantServiceProvider;

/**
 * The same application with Laravel Pennant installed.
 */
abstract class PennantTestCase extends TestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PennantServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('pennant.default', 'array');
    }
}
