<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Barker\Http\Middleware\ProtocolHttp;
use RefactorCircus\Keystone\Packages\PackageRegistry;

it('registers Barker with the shared runtime', function () {
    $package = app(PackageRegistry::class)->get('barker');

    expect($package->label)->toBe('Barker')
        ->and($package->owns(Barker::class))->toBeTrue()
        ->and($package->authorizes())->toBeFalse();
});

it('registers one provider per domain', function () {
    foreach (BarkerServiceProvider::DOMAINS as $domain) {
        expect(app()->getProvider($domain))->toBeInstanceOf($domain);
    }

    expect(array_map(class_basename(...), BarkerServiceProvider::DOMAINS))->toEqualCanonicalizing([
        'DiscoveryServiceProvider', 'SigningServiceProvider', 'AgentServiceProvider',
        'IdentityServiceProvider', 'CatalogServiceProvider', 'LocationServiceProvider',
    ]);
});

it('binds Barker as a singleton', function () {
    expect(app(Barker::class))->toBe(app(Barker::class));
});

it('aliases the protocol HTTP middleware', function () {
    expect(app(Router::class)->getMiddleware())->toHaveKey('barker.http', ProtocolHttp::class);
});

it('merges the package config and loads its translations', function () {
    expect(config('barker.routes.prefix'))->toBe('ucp')
        ->and(__('barker::http.internal_error'))->toBe('An internal error occurred.');
});

it('publishes config and translations under their tags', function (string $tag, array $files) {
    $paths = array_values(ServiceProvider::pathsToPublish(BarkerServiceProvider::class, $tag));

    expect($paths)->toEqualCanonicalizing(array_map(fn (string $file): string => $file === 'config' ? config_path('barker.php') : lang_path('vendor/barker'), $files));
})->with([
    'barker-config' => ['barker-config', ['config']],
    'barker-lang' => ['barker-lang', ['lang']],
    'barker' => ['barker', ['config', 'lang']],
]);

it('derives the extension namespace from the app url', function () {
    expect(app(Barker::class)->extensionNamespace())->toBe('test.shop');

    config(['app.url' => 'https://shop.example.com']);
    expect(app(Barker::class)->extensionNamespace())->toBe('com.example.shop');

    config(['barker.extensions.namespace' => 'com.acme']);
    expect(app(Barker::class)->extensionNamespace())->toBe('com.acme');

    config(['barker.extensions.namespace' => null, 'app.url' => null]);
    expect(app(Barker::class)->extensionNamespace())->toBe('');
});

it('lists the paths a host opens to CORS', function () {
    expect(app(Barker::class)->corsPaths())->toBe(['.well-known/ucp', 'ucp/catalog/*', 'ucp/locations/*', 'ucp/mcp']);

    config(['barker.routes.prefix' => '', 'barker.mcp.web.route' => '/agents/mcp/']);
    expect(app(Barker::class)->corsPaths())->toBe(['.well-known/ucp', 'catalog/*', 'locations/*', 'agents/mcp']);
});
