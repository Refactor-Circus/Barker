<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use RefactorCircus\Barker\BarkerServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            BarkerServiceProvider::class,
        ];
    }
}
