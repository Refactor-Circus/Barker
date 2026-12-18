<?php

declare(strict_types=1);

use RefactorCircus\Barker\Barker;

it('resolves the singleton', function () {
    expect(app(Barker::class))->toBeInstanceOf(Barker::class);
});

it('returns the same instance from the container', function () {
    expect(app(Barker::class))->toBe(app(Barker::class));
});

it('merges the package config', function () {
    expect(config('barker.placeholder'))->toBe('default');
});

it('loads the package translations', function () {
    expect(trans('barker::messages.placeholder'))->toBe('Barker placeholder translation.');
});

it('registers the artisan command', function () {
    $this->artisan('barker:placeholder')
        ->expectsOutputToContain('Barker placeholder command executed.')
        ->assertSuccessful();
});
