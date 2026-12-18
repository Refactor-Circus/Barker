<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Laravel\Mcp\Server as McpServer;
use Laravel\Mcp\Server\Tool;
use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Barker\Domains\Signing\Contracts\Verifier;
use RefactorCircus\Barker\Domains\Signing\Support\ContentDigest;
use RefactorCircus\Barker\Mcp\Adapter\BarkerServer;
use RefactorCircus\Barker\Mcp\Tools\UcpTool;
use RefactorCircus\Barker\Mcp\UcpTools;
use RefactorCircus\Keystone\Mcp\McpHooks;
use RefactorCircus\Keystone\Mcp\Server as KeystoneServer;
use RefactorCircus\Keystone\Packages\PackageRegistry;

/*
 * The MCP edge: Barker's own route, transport, tool list and server.
 */

/**
 * Register Barker's MCP routes again, on an empty route table, under the
 * config given.
 *
 * @param  array<string, mixed>  $config
 */
function mcpRebootWith(array $config): void
{
    config($config);
    app(Router::class)->setRoutes(new RouteCollection);

    (new BarkerServiceProvider(app()))->boot();

    app(Router::class)->getRoutes()->refreshNameLookups();
}

function mcpRoute(string $uri = 'ucp/mcp', string $method = 'POST'): ?Route
{
    foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
        if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
            return $route;
        }
    }

    return null;
}

/**
 * A legacy `initialize` request.
 *
 * @return array<string, mixed>
 */
function mcpInitializeParams(): array
{
    return ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']];
}

beforeEach(function () {
    config(['barker.locations.list' => [['id' => 'loc_a', 'name' => 'Store A']]]);
});

describe('the route', function () {
    it('is Barker\'s own, with mcp.web.middleware and none of laravel/mcp\'s', function () {
        $route = mcpRoute();

        expect($route)->not->toBeNull()
            ->and($route?->getName())->toBe('barker.mcp')
            ->and($route?->gatherMiddleware())->toBe(['barker.http:mcp', 'barker.identity', 'barker.throttle'])
            ->and(array_filter(app(Router::class)->gatherRouteMiddleware($route), fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'Laravel\\Mcp\\')))->toBe([]);
    });

    it('answers GET and DELETE with 405 and Allow: POST', function (string $method) {
        $this->call($method, mcpEndpoint())->assertStatus(405)->assertHeader('Allow', 'POST');
    })->with(['GET', 'DELETE']);

    it('follows mcp.web.route and mcp.web.enabled', function () {
        mcpRebootWith(['barker.mcp.web.route' => '/agents/ucp/']);

        expect(mcpRoute('agents/ucp'))->not->toBeNull()
            ->and(mcpRoute('agents/ucp', 'GET'))->not->toBeNull()
            ->and(mcpRoute())->toBeNull();

        mcpRebootWith(['barker.mcp.web.enabled' => false]);

        expect(mcpRoute())->toBeNull()
            ->and(mcpRoute('ucp/mcp', 'GET'))->toBeNull()
            ->and(mcpRoute('ucp/mcp', 'DELETE'))->toBeNull();
    });

    it('has no status middleware alias and names no Keystone server', function () {
        expect(app(Router::class)->getMiddleware())->not->toHaveKey('barker.mcp-status')
            ->and(app(PackageRegistry::class)->get('barker')->server)->toBeNull()
            ->and(config('barker.mcp'))->not->toHaveKey('local');
    });
});

describe('the server', function () {
    it('extends laravel/mcp\'s Server, not Keystone\'s', function () {
        expect(is_subclass_of(BarkerServer::class, McpServer::class))->toBeTrue()
            ->and(is_subclass_of(BarkerServer::class, KeystoneServer::class))->toBeFalse();
    });

    it('serves no tool or instructions another package hooks onto every server', function () {
        app(McpHooks::class)
            ->tools(fn (): array => [new class extends Tool
            {
                protected string $name = 'hooked-tool';
            }])
            ->instructions(fn (): string => 'Hooked instructions.');

        expect(array_keys(mcpTools()))->toBe(['search_catalog', 'lookup_catalog', 'get_product', 'search_locations', 'lookup_locations'])
            ->and(mcpRequest('initialize', mcpInitializeParams())->json('result.instructions'))->toBe(__('barker::mcp.instructions'))
            ->and(mcpRequest('server/discover', ['_meta' => mcpMeta()])->json('result.instructions'))->toBe(__('barker::mcp.instructions'));
    });

    it('serves translatable instructions under Barker\'s name', function () {
        app('translator')->addLines(['mcp.instructions' => 'Translated instructions.'], 'en', 'barker');

        mcpRequest('initialize', mcpInitializeParams())->assertOk()
            ->assertJsonPath('result.instructions', 'Translated instructions.')
            ->assertJsonPath('result.serverInfo.name', 'Barker');
    });
});

describe('tools/list', function () {
    it('lists the five protocol tools, flat, in a fixed order', function () {
        expect(array_keys(mcpTools()))->toBe(['search_catalog', 'lookup_catalog', 'get_product', 'search_locations', 'lookup_locations']);
    });

    it('lists each tool exactly as its definition', function () {
        $definitions = array_map(fn (UcpTool $tool): array => $tool->definition(), app(UcpTools::class)->listed());

        expect(array_values(mcpTools()))->toEqual(json_decode((string) json_encode($definitions), true))
            ->and(array_keys(mcpTools()['search_catalog']))->toBe(['name', 'title', 'description', 'inputSchema', 'outputSchema', 'annotations']);
    });

    it('lists a tool only while its surface is on', function (array $config, array $tools) {
        config($config);

        expect(array_keys(mcpTools()))->toBe($tools);
    })->with([
        'catalog off' => [['barker.catalog.enabled' => false], ['search_locations', 'lookup_locations']],
        'locations off' => [['barker.locations.enabled' => false], ['search_catalog', 'lookup_catalog', 'get_product']],
        'no locations' => [['barker.locations.list' => []], ['search_catalog', 'lookup_catalog', 'get_product']],
    ]);

    it('refuses a call to a tool that is not listed', function () {
        config(['barker.catalog.enabled' => false]);

        $response = mcpCall('search_catalog', ['query' => 'boots']);

        expect($response)->toMatchUcpSchema('transports/jsonrpc.json#/$defs/error_response');
        $response->assertStatus(400)->assertJsonPath('error.code', -32602);
    });
});

describe('the transport', function () {
    it('answers a notification with 202 and no body', function () {
        $response = $this->postJson(mcpEndpoint(), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $response->assertStatus(202);
        expect($response->getContent())->toBe('');
    });

    it('answers JSON-RPC errors outside UCP with 404, 400 and JSON', function () {
        mcpRequest('resources/unknown')->assertStatus(404)->assertJsonPath('error.code', -32601);

        $this->call('POST', mcpEndpoint(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{not json')
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('error.code', -32700);
    });

    it('echoes Request-Id', function () {
        mcpRequest('tools/list', headers: ['Request-Id' => 'req-42'])->assertOk()->assertHeader('Request-Id', 'req-42');
        mcpCall('search_catalog', ['query' => 'boots'], ['Request-Id' => 'req-43'], profile: null)->assertHeader('Request-Id', 'req-43');
    });

    it('signs a tools/call answer whose operation is listed in signatures.responses', function () {
        config([
            'barker.signing.keys' => [['pem' => testSigningKeyPem(), 'status' => 'active']],
            'barker.signatures.responses' => ['search_catalog'],
        ]);
        fakeCatalog()->product('boots', title: 'Boots');

        $signed = mcpCall('search_catalog', ['query' => 'boots'])->assertOk();
        $unsigned = mcpCall('lookup_catalog', ['ids' => ['boots']])->assertOk();

        expect($signed->headers->get('Content-Digest'))->toBe(ContentDigest::create((string) $signed->getContent()))
            ->and(app(Verifier::class)->verifyResponse($signed->baseResponse, [publicJwkFor(testSigningKeyPem())])->verified)->toBeTrue()
            ->and($unsigned->headers->has('Signature'))->toBeFalse()
            ->and(mcpRequest('tools/list')->headers->has('Signature'))->toBeFalse();
    });
});

describe('origins', function () {
    it('refuses a foreign Origin with 403 and -32600', function () {
        $response = mcpRequest('tools/list', headers: ['Origin' => 'https://evil.test']);

        $response->assertStatus(403)->assertJsonPath('error.code', -32600);
        expect($response)->toMatchUcpSchema('transports/jsonrpc.json#/$defs/error_response');
    });

    it('lets through no Origin, loopback, app.url and allowed origins', function (array $config, ?string $origin) {
        config($config);

        mcpRequest('tools/list', headers: $origin === null ? [] : ['Origin' => $origin])->assertOk();
    })->with([
        'none' => [[], null],
        'loopback' => [[], 'http://localhost:5173'],
        'app.url' => [['app.url' => 'https://shop.test'], 'https://SHOP.test:443'],
        'listed' => [['barker.mcp.web.allowed_origins' => ['https://agent.example']], 'https://agent.example'],
        'any' => [['barker.mcp.web.allowed_origins' => ['*']], 'https://evil.test'],
    ]);
});

/**
 * The `_meta` of a 2026-07-28 request.
 *
 * @return array<string, mixed>
 */
function mcpMeta(): array
{
    return [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => (object) [],
    ];
}
