<?php

declare(strict_types=1);

use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;

const BARKER_CONFIG = __DIR__.'/../../config/barker.php';

/**
 * Boot Barker's provider again against the current config.
 */
function bootBarker(): void
{
    (new BarkerServiceProvider(app()))->boot();
}

it('has every documented section', function () {
    expect(array_keys(require BARKER_CONFIG))->toBe([
        'discovery', 'routes', 'mcp', 'http', 'agent', 'signatures', 'signing', 'identity', 'identity_linking',
        'catalog', 'pricing', 'currency', 'currencies', 'limits', 'search', 'locations', 'continue_urls',
        'errors', 'extensions', 'showroom', 'polycart', 'roster', 'guardian', 'cortex', 'audit', 'spotlight',
    ]);
});

it('gives every section a banner', function () {
    $source = (string) file_get_contents(BARKER_CONFIG);

    foreach (array_keys(require BARKER_CONFIG) as $section) {
        $position = strpos($source, "    '{$section}' =>");
        $before = substr($source, 0, (int) $position);

        expect($position)->not->toBeFalse()
            ->and(rtrim($before))->toEndWith('*/', "Section [{$section}] has no banner.");
    }
});

it('says the public surfaces are public by design and names their middleware', function () {
    $source = (string) file_get_contents(BARKER_CONFIG);

    foreach (['REST Routes', 'MCP Server'] as $banner) {
        $start = (int) strpos($source, "| {$banner}");
        $text = substr($source, $start, (int) strpos($source, '*/', $start) - $start);

        expect($text)->toContain('PUBLIC BY DESIGN')
            ->toContain('barker.identity')
            ->toContain('barker.throttle');
    }
});

it('reads env() only as a default and coerces booleans strictly', function () {
    $source = (string) file_get_contents(BARKER_CONFIG);

    preg_match_all("/'enabled' => ([^\n]+),\n/", $source, $flags);
    preg_match_all('/env\(/', $source, $envs);
    preg_match_all("/env\('BARKER_[A-Z0-9_]+'(, [^)]*)?\)/", $source, $named);

    expect($flags[1])->not->toBeEmpty()
        ->and($flags[1])->each(fn ($flag) => $flag->toStartWith('filter_var(env(')->toEndWith('FILTER_VALIDATE_BOOLEAN)'))
        ->and(count($named[0]))->toBe(count($envs[0]));
});

it('ships safe defaults', function () {
    expect(config('barker.discovery.max_age'))->toBe(300)
        ->and(config('barker.routes.middleware'))->toBe(['barker.http', 'barker.identity', 'barker.throttle', 'barker.negotiate'])
        ->and(config('barker.mcp.web.middleware'))->toBe(['barker.http:mcp', 'barker.identity', 'barker.throttle'])
        ->and(config('barker.mcp.web.allowed_origins'))->toBe([])
        ->and(config('barker.http.require_request_id'))->toBeTrue()
        ->and(config('barker.agent.required'))->toBeTrue()
        ->and(config('barker.agent.trust'))->toBe('allow_all')
        ->and(config('barker.signatures.inbound'))->toBe('optional')
        ->and(config('barker.signing.keys'))->toBe([])
        ->and(config('barker.identity.audience.enforce'))->toBeTrue()
        ->and(config('barker.identity.binding.mode'))->toBe('registered')
        ->and(config('barker.identity_linking.scopes'))->toBe([])
        ->and(config('barker.showroom.enabled'))->toBeFalse()
        ->and(config('barker.polycart.enabled'))->toBeFalse()
        ->and(config('barker.roster.enabled'))->toBeFalse()
        ->and(config('barker.guardian.enabled'))->toBeTrue()
        ->and(config('barker.cortex.enabled'))->toBeFalse()
        ->and(config('barker.locations.list'))->toBe([])
        ->and(config('barker.currencies'))->toBe(['USD']);
});

it('boots with the shipped config', function () {
    bootBarker();
})->throwsNoExceptions();

it('fails at boot, naming the key, on a config it cannot serve', function (array $config, string $key) {
    config($config);

    try {
        bootBarker();
    } catch (InvalidConfigurationException $exception) {
        expect($exception->key)->toBe($key)
            ->and($exception->getMessage())->toContain("[{$key}]");

        return;
    }

    $this->fail("Boot accepted an invalid [{$key}].");
})->with([
    'max_age under 60' => [['barker.discovery.max_age' => 59], 'barker.discovery.max_age'],
    'two active keys' => [['barker.signing.keys' => [['pem' => 'a', 'status' => 'active'], ['pem' => 'b', 'status' => 'active']]], 'barker.signing.keys'],
    'namespace not reverse-domain' => [['barker.extensions.namespace' => 'Not A Domain'], 'barker.extensions.namespace'],
    'namespace not derivable' => [['app.url' => 'http://localhost'], 'barker.extensions.namespace'],
    'unserved linking scope' => [['barker.identity_linking.scopes' => ['dev.ucp.shopping.checkout:write' => []]], 'barker.identity_linking.scopes'],
    'linking scopes as a list' => [['barker.identity_linking.scopes' => [UcpScope::CatalogSearch->value]], 'barker.identity_linking.scopes'],
    'showroom without a title attribute' => [['barker.showroom.enabled' => true, 'barker.showroom.attributes.price' => 'price'], 'barker.showroom.attributes.title'],
    'showroom without a price attribute' => [['barker.showroom.enabled' => 'true', 'barker.showroom.attributes.title' => 'name'], 'barker.showroom.attributes.price'],
    'polycart without a cart type' => [['barker.polycart.enabled' => true], 'barker.polycart.cart_type'],
    'roster without a source' => [['barker.roster.enabled' => true, 'barker.roster.source' => ' '], 'barker.roster.source'],
]);

it('accepts what it validates when it is right', function () {
    config([
        'barker.discovery.max_age' => 60,
        'barker.signing.keys' => [['pem' => 'a', 'status' => 'active'], ['pem' => 'b', 'status' => 'retiring']],
        'barker.identity_linking.scopes' => [UcpScope::CatalogSearch->value => [], UcpScope::CatalogLookup->value => []],
        'barker.showroom.enabled' => true,
        'barker.showroom.attributes.title' => 'name',
        'barker.showroom.attributes.price' => 'price',
        'barker.polycart.enabled' => true,
        'barker.polycart.cart_type' => 'cart',
        'barker.roster.enabled' => true,
        'barker.roster.source' => 'erp',
    ]);

    bootBarker();
})->throwsNoExceptions();

it('needs no namespace while the catalog is off', function () {
    config(['barker.catalog.enabled' => false, 'app.url' => 'http://localhost']);

    bootBarker();
})->throwsNoExceptions();

describe('in production', function () {
    beforeEach(fn () => app()->detectEnvironment(fn (): string => 'production'));

    // Testbench rolls migrations back after each test, which asks first in production.
    afterEach(fn () => app()->detectEnvironment(fn (): string => 'testing'));

    it('requires https endpoints in production', function (array $config, string $key) {
        config($config);

        expect(fn () => bootBarker())->toThrow(InvalidConfigurationException::class, "[{$key}]");
    })->with([
        'http app url' => [['app.url' => 'http://shop.test'], 'barker.routes.prefix'],
        'http MCP route' => [['barker.mcp.web.route' => 'http://shop.test/ucp/mcp'], 'barker.mcp.web.route'],
    ]);

    it('allows https endpoints, or switched-off ones, in production', function (array $config) {
        config($config);

        bootBarker();
    })->with([
        'https' => [[]],
        'surfaces off' => [['app.url' => 'http://shop.test', 'barker.extensions.namespace' => 'test.shop', 'barker.routes.enabled' => false, 'barker.mcp.web.enabled' => 'false']],
    ])->throwsNoExceptions();
});

it('allows http endpoints outside production', function () {
    config(['app.url' => 'http://shop.test']);

    bootBarker();
})->throwsNoExceptions();
