<?php

declare(strict_types=1);

namespace RefactorCircus\Barker;

use Illuminate\Support\ServiceProvider;
use RefactorCircus\Barker\Console\Commands\BarkerCommand;

class BarkerServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/barker.php', 'barker');

        $this->app->singleton(Barker::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/barker.php');

        $this->loadTranslationsFrom(__DIR__.'/../lang', 'barker');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/barker.php' => config_path('barker.php'),
        ], ['barker', 'barker-config']);

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/barker'),
        ], ['barker', 'barker-lang']);

        $this->commands([
            BarkerCommand::class,
        ]);
    }
}
