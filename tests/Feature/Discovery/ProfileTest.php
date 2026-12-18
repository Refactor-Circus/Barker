<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Discovery\DiscoveryServiceProvider;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Protocol;

/**
 * Boot the Discovery provider again on an empty route table with the
 * config, as an application booting with it would.
 *
 * @param  array<string, mixed>  $config
 */
function rebootDiscoveryWith(array $config): void
{
    config($config);
    app(Router::class)->setRoutes(new RouteCollection);

    (new DiscoveryServiceProvider(app()))->boot();

    app(Router::class)->getRoutes()->refreshNameLookups();
}

/**
 * The first endpoint of the shopping service.
 */
function shoppingEndpoint(TestResponse $response): mixed
{
    return $response->json('ucp.services')[Protocol::SHOPPING_SERVICE][0]['endpoint'] ?? null;
}

/**
 * @param  array<string, string>  $headers
 */
function getProfile(array $headers = []): TestResponse
{
    return test()->get('/.well-known/ucp', $headers);
}

/**
 * The profile as JSON objects, so `{}` stays distinct from `[]`.
 */
function profileObject(TestResponse $response): stdClass
{
    $profile = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);

    return $profile instanceof stdClass ? $profile : throw new RuntimeException('The profile is not an object.');
}

/**
 * The advertised entries, flattened: `service:{name}:{transport}` and
 * `capability:{name}`.
 *
 * @return list<string>
 */
function profileEntries(TestResponse $response): array
{
    $ucp = $response->json('ucp');
    $entries = [];

    foreach ($ucp['services'] ?? [] as $name => $services) {
        foreach ($services as $service) {
            $entries[] = "service:{$name}:{$service['transport']}";
        }
    }

    foreach (array_keys($ucp['capabilities'] ?? []) as $name) {
        $entries[] = "capability:{$name}";
    }

    sort($entries);

    return $entries;
}

/**
 * Every surface on, with one location to serve.
 */
function serveEverySurface(): void
{
    config([
        'barker.routes.enabled' => true,
        'barker.mcp.web.enabled' => true,
        'barker.catalog.enabled' => true,
        'barker.locations.enabled' => true,
        'barker.locations.list' => [['id' => 'store-1', 'name' => 'Main store']],
        'barker.identity_linking.enabled' => true,
    ]);
}

// Testbench rolls migrations back after each test, which asks first in production.
afterEach(fn () => app()->detectEnvironment(fn (): string => 'testing'));

it('serves the business profile at the host root', function () {
    serveEverySurface();

    $response = getProfile()->assertOk();

    expect($response)->toMatchUcpSchema('profile.json#/$defs/business_schema')
        ->and($response->headers->get('Content-Type'))->toContain('application/json')
        ->and(route('barker.profile'))->toBe('https://shop.test/.well-known/ucp')
        ->and(Route::getRoutes()->getByName('barker.profile')?->gatherMiddleware())->toBe(['api']);

    $profile = profileObject($response);

    expect($profile->ucp->version)->toBe(Protocol::VERSION)
        ->and($profile->ucp->payment_handlers)->toEqual(new stdClass)
        ->and($profile->keys)->toBe([])
        ->and(property_exists($profile->ucp, 'supported_versions'))->toBeFalse();
});

it('advertises both transports of each service, and the capabilities of every surface that is on', function () {
    serveEverySurface();

    $response = getProfile()->assertOk();
    $ucp = $response->json('ucp');

    expect($ucp['services'][Protocol::SHOPPING_SERVICE])->toBe([
        [
            'version' => Protocol::VERSION,
            'spec' => Protocol::specUrl('overview'),
            'transport' => 'rest',
            'schema' => Protocol::serviceSchemaUrl('shopping', 'rest.openapi.json'),
            'endpoint' => 'https://shop.test/ucp',
        ],
        [
            'version' => Protocol::VERSION,
            'spec' => Protocol::specUrl('overview'),
            'transport' => 'mcp',
            'schema' => Protocol::serviceSchemaUrl('shopping', 'mcp.openrpc.json'),
            'endpoint' => 'https://shop.test/ucp/mcp',
        ],
    ])->and($ucp['services'][Protocol::COMMON_SERVICE])->toBe([
        [
            'version' => Protocol::VERSION,
            'spec' => Protocol::specUrl('overview'),
            'transport' => 'rest',
            'schema' => Protocol::serviceSchemaUrl('common', 'rest.openapi.json'),
            'endpoint' => 'https://shop.test/ucp',
        ],
        [
            'version' => Protocol::VERSION,
            'spec' => Protocol::specUrl('overview'),
            'transport' => 'mcp',
            'schema' => Protocol::serviceSchemaUrl('common', 'mcp.openrpc.json'),
            'endpoint' => 'https://shop.test/ucp/mcp',
        ],
    ]);

    $base = 'https://ucp.dev/'.Protocol::VERSION;

    expect($ucp['capabilities'])->toMatchArray([
        'dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION, 'spec' => $base.'/specification/shopping/catalog/search', 'schema' => $base.'/schemas/shopping/catalog_search.json']],
        'dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION, 'spec' => $base.'/specification/shopping/catalog/lookup', 'schema' => $base.'/schemas/shopping/catalog_lookup.json']],
        'dev.ucp.common.location.search' => [['version' => Protocol::VERSION, 'spec' => $base.'/specification/common/location/search', 'schema' => $base.'/schemas/common/location_search.json']],
        'dev.ucp.common.location.lookup' => [['version' => Protocol::VERSION, 'spec' => $base.'/specification/common/location/lookup', 'schema' => $base.'/schemas/common/location_lookup.json']],
    ])->and($ucp['capabilities']['dev.ucp.common.identity_linking'][0])->toMatchArray([
        'version' => Protocol::VERSION,
        'spec' => $base.'/specification/common/identity-linking',
        'schema' => $base.'/schemas/common/identity_linking.json',
    ]);

    expect(profileEntries($response))->not->toContain('capability:dev.ucp.shopping.cart')
        ->and(implode(' ', profileEntries($response)))->not->toContain('checkout')
        ->and(implode(' ', profileEntries($response)))->not->toContain('order');

    foreach ($ucp['services'] as $services) {
        foreach ($services as $service) {
            expect($service['endpoint'])->not->toEndWith('/');
        }
    }
});

it('drops exactly the entries of a surface that is off', function (string $key, mixed $value, array $dropped) {
    serveEverySurface();
    $all = profileEntries(getProfile());

    config([$key => $value]);
    $response = getProfile()->assertOk();

    expect($response)->toMatchUcpSchema('profile.json#/$defs/business_schema')
        ->and(array_values(array_diff($all, profileEntries($response))))->toBe($dropped)
        ->and(array_values(array_diff(profileEntries($response), $all)))->toBe([]);
})->with([
    'REST' => ['barker.routes.enabled', false, ['service:dev.ucp.common:rest', 'service:dev.ucp.shopping:rest']],
    'MCP' => ['barker.mcp.web.enabled', false, ['service:dev.ucp.common:mcp', 'service:dev.ucp.shopping:mcp']],
    'the catalog' => ['barker.catalog.enabled', false, ['capability:dev.ucp.shopping.catalog.lookup', 'capability:dev.ucp.shopping.catalog.search']],
    'locations' => ['barker.locations.enabled', false, ['capability:dev.ucp.common.location.lookup', 'capability:dev.ucp.common.location.search', 'service:dev.ucp.common:mcp', 'service:dev.ucp.common:rest']],
    'locations, with none to serve' => ['barker.locations.list', [], ['capability:dev.ucp.common.location.lookup', 'capability:dev.ucp.common.location.search', 'service:dev.ucp.common:mcp', 'service:dev.ucp.common:rest']],
    'identity linking' => ['barker.identity_linking.enabled', false, ['capability:dev.ucp.common.identity_linking']],
]);

it('keeps empty registries as objects', function () {
    config([
        'barker.routes.enabled' => false,
        'barker.mcp.web.enabled' => false,
        'barker.catalog.enabled' => false,
        'barker.locations.enabled' => false,
        'barker.identity_linking.enabled' => false,
    ]);

    $response = getProfile()->assertOk();

    expect($response)->toMatchUcpSchema('profile.json#/$defs/business_schema')
        ->and((string) $response->getContent())->toContain('"services":{}', '"capabilities":{}', '"payment_handlers":{}');
});

it('sends the cache headers and a strong ETag over the body', function () {
    config(['barker.discovery.max_age' => 120]);

    $response = getProfile()->assertOk();

    expect($response->headers->get('Cache-Control'))->toBe('max-age=120, public')
        ->and($response->headers->get('Vary'))->toBe('Accept-Encoding')
        ->and($response->headers->get('ETag'))->toBe('"'.hash('sha256', (string) $response->getContent()).'"');
});

it('answers 304 with no body when If-None-Match names the ETag', function (Closure $header) {
    $etag = (string) getProfile()->headers->get('ETag');

    $response = getProfile(['If-None-Match' => $header($etag)])->assertStatus(304);

    expect($response->getContent())->toBe('')
        ->and($response->headers->get('ETag'))->toBe($etag)
        ->and($response->headers->get('Cache-Control'))->toContain('public');
})->with([
    'the tag' => [fn (string $etag): string => $etag],
    'any tag' => [fn (): string => '*'],
    'a list holding it' => [fn (string $etag): string => '"stale", '.$etag],
    'its weak form' => [fn (string $etag): string => 'W/'.$etag],
]);

it('answers 200 when If-None-Match names another tag', function () {
    getProfile(['If-None-Match' => '"stale"'])->assertOk();
});

it('changes the ETag when the profile changes', function () {
    $before = getProfile()->headers->get('ETag');

    config(['barker.catalog.enabled' => false]);

    expect(getProfile()->headers->get('ETag'))->not->toBe($before);
});

it('publishes the public JWK of each configured key, never the private material', function () {
    $pem = testSigningKeyPem();
    config(['barker.signing.keys' => [['pem' => $pem, 'status' => 'active']]]);

    $response = getProfile()->assertOk();

    expect($response)->toMatchUcpSchema('profile.json#/$defs/business_schema')
        ->and($response->json('keys'))->toBe([publicJwkFor($pem)])
        ->and($response->json('keys.0'))->toHaveKeys(['kid', 'kty', 'crv', 'x', 'y', 'use', 'alg'])
        ->and($response->json('keys.0'))->not->toHaveKey('d')
        ->and((string) $response->getContent())->not->toContain('PRIVATE KEY');
});

it('skips a bad key and still answers 200', function () {
    Log::spy();
    $pem = testSigningKeyPem();
    config(['barker.signing.keys' => [['pem' => 'not a key', 'status' => 'active'], ['pem' => $pem, 'status' => 'active']]]);

    $response = getProfile()->assertOk();

    expect($response->json('keys'))->toBe([publicJwkFor($pem)]);
    Log::shouldHaveReceived('warning')->once();
});

it('advertises no identity-linking scopes by default, as an object', function () {
    $response = getProfile()->assertOk();
    $config = profileObject($response)->ucp->capabilities->{'dev.ucp.common.identity_linking'}[0]->config;

    expect($config->scopes)->toEqual(new stdClass)
        ->and(property_exists($config, 'providers'))->toBeFalse()
        ->and((string) $response->getContent())->toContain('"scopes":{}')
        ->and(profileObject($response)->ucp->capabilities->{'dev.ucp.common.identity_linking'}[0])
        ->toMatchUcpSchema('common/identity_linking.json#/$defs/dev.ucp.common.identity_linking/business_schema');
});

it('advertises the configured scopes and providers', function () {
    config([
        'barker.identity_linking.scopes' => [
            UcpScope::CatalogSearch->value => [],
            UcpScope::CatalogLookup->value => ['description' => ['plain' => 'See your account prices.']],
        ],
        'barker.identity_linking.providers' => [
            'com.example.idp' => [['type' => 'oauth2', 'auth_url' => 'https://idp.example.com']],
        ],
    ]);

    $response = getProfile()->assertOk();
    $config = profileObject($response)->ucp->capabilities->{'dev.ucp.common.identity_linking'}[0]->config;

    expect($response)->toMatchUcpSchema('profile.json#/$defs/business_schema')
        ->and(profileObject($response)->ucp->capabilities->{'dev.ucp.common.identity_linking'}[0])
        ->toMatchUcpSchema('common/identity_linking.json#/$defs/dev.ucp.common.identity_linking/business_schema')
        ->and(array_keys((array) $config->scopes))->toBe([UcpScope::CatalogSearch->value, UcpScope::CatalogLookup->value])
        ->and($config->scopes->{UcpScope::CatalogSearch->value})->toEqual(new stdClass)
        ->and($config->scopes->{UcpScope::CatalogLookup->value}->description->plain)->toBe('See your account prices.')
        ->and($config->providers->{'com.example.idp'}[0]->auth_url)->toBe('https://idp.example.com');
});

it('advertises https endpoints in production', function () {
    serveEverySurface();
    app()->detectEnvironment(fn (): string => 'production');

    $response = test()->get('http://shop.test/.well-known/ucp')->assertOk();

    foreach ($response->json('ucp.services') as $services) {
        foreach ($services as $service) {
            expect($service['endpoint'])->toStartWith('https://shop.test/');
        }
    }
});

it('stays at the host root whatever the route prefix is', function () {
    rebootDiscoveryWith(['barker.routes.prefix' => 'api/commerce']);

    $response = getProfile()->assertOk();

    expect(shoppingEndpoint($response))->toBe('https://shop.test/api/commerce')
        ->and(route('barker.profile'))->toBe('https://shop.test/.well-known/ucp');

    test()->get('/api/commerce/.well-known/ucp')->assertNotFound();
});

it('advertises the app root, without a trailing slash, when the prefix is empty', function () {
    rebootDiscoveryWith(['barker.routes.prefix' => '']);

    expect(shoppingEndpoint(getProfile()->assertOk()))->toBe('https://shop.test');
});

it('serves no profile while discovery is off', function () {
    rebootDiscoveryWith(['barker.discovery.enabled' => false]);

    getProfile()->assertNotFound();

    expect(Route::has('barker.profile'))->toBeFalse();
});
