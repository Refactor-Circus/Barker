<?php

declare(strict_types=1);

use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Identity\IdentityServiceProvider;
use RefactorCircus\Guardian\Domains\OAuth\Services\ScopeCatalog;
use RefactorCircus\Guardian\Domains\ResourceServer\Services\ProtectedResources;

/**
 * Boot the Identity provider again on fresh Guardian registries, as an
 * application booting with the current config would.
 */
function rebootIdentity(): void
{
    app()->forgetInstance(ProtectedResources::class);
    app()->forgetInstance(ScopeCatalog::class);

    (new IdentityServiceProvider(app()))->boot();
}

it('adds the UCP scopes to Guardian\'s scope catalog, described', function () {
    $catalog = app(ScopeCatalog::class)->all();

    foreach (UcpScope::cases() as $scope) {
        expect($catalog)->toHaveKey($scope->value)
            ->and($catalog[$scope->value])->toBe($scope->description());
    }

    expect(app(Barker::class)->scopes())->toBe([
        UcpScope::CatalogSearch->value => UcpScope::CatalogSearch->description(),
        UcpScope::CatalogLookup->value => UcpScope::CatalogLookup->description(),
    ]);
});

it('protects the REST and MCP endpoints as Guardian resources', function () {
    $resources = app(ProtectedResources::class);
    $rest = $resources->find('barker-rest');
    $mcp = $resources->find('barker-mcp');

    expect($rest)->not->toBeNull()
        ->and($rest->identifier())->toBe('https://shop.test/ucp')
        ->and($rest->name)->toBe('UCP REST API')
        ->and($rest->scopes)->toBe(UcpScope::values())
        ->and($rest->paths)->toBe(['ucp'])
        ->and($mcp)->not->toBeNull()
        ->and($mcp->identifier())->toBe('https://shop.test/ucp/mcp')
        ->and($mcp->scopes)->toBe(UcpScope::values())
        ->and($mcp->paths)->toBe(['ucp/mcp'])
        ->and($resources->forRequest(request()->create('/ucp/catalog/search'))?->key)->toBe('barker-rest')
        ->and($resources->forRequest(request()->create('/ucp/mcp'))?->key)->toBe('barker-mcp');

    foreach (app(Barker::class)->protectedResources() as $key => $resource) {
        expect($resources->find($key)?->identifier())->toBe($resource['resource'])
            ->and($resources->find($key)?->metadataUrl())->toBe($resource['metadata_url']);
    }
});

it('serves the RFC 9728 metadata of each endpoint', function (string $path, string $resource) {
    $this->getJson('/.well-known/oauth-protected-resource/'.$path)
        ->assertOk()
        ->assertJsonPath('resource', $resource)
        ->assertJsonPath('scopes_supported', UcpScope::values())
        ->assertJsonPath('bearer_methods_supported', ['header']);
})->with([
    'REST' => ['ucp', 'https://shop.test/ucp'],
    'MCP' => ['ucp/mcp', 'https://shop.test/ucp/mcp'],
]);

it('follows the configured REST prefix and MCP route', function () {
    config(['barker.routes.prefix' => 'agents', 'barker.mcp.web.route' => 'agents/rpc']);
    rebootIdentity();

    expect(app(ProtectedResources::class)->find('barker-rest')?->identifier())->toBe('https://shop.test/agents')
        ->and(app(ProtectedResources::class)->find('barker-mcp')?->identifier())->toBe('https://shop.test/agents/rpc');
});

it('registers nothing with Guardian while the integration is off', function () {
    config(['barker.guardian.enabled' => false]);
    rebootIdentity();

    expect(app(ProtectedResources::class)->find('barker-rest'))->toBeNull()
        ->and(app(ScopeCatalog::class)->all())->not->toHaveKey(UcpScope::CatalogSearch->value)
        ->and(app(Barker::class)->protectedResources())->toHaveKeys(['barker-rest', 'barker-mcp']);
});
