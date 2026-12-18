<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Tool;
use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Barker\Http\Middleware\McpStatus;
use RefactorCircus\Barker\Mcp\BarkerServer;
use RefactorCircus\Keystone\Mcp\McpHooks;
use RefactorCircus\Keystone\Mcp\Server;
use RefactorCircus\Keystone\Packages\PackageRegistry;

/*
 * AC 57: the server, its route and its tool list.
 */

/**
 * Register Barker's MCP server again, on an empty route table, under the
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

function mcpRoute(string $uri = 'ucp/mcp'): ?Route
{
    foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
        if ($route->uri() === $uri && in_array('POST', $route->methods(), true)) {
            return $route;
        }
    }

    return null;
}

beforeEach(function () {
    config(['barker.locations.list' => [['id' => 'loc_a', 'name' => 'Store A']]]);
});

it('is the package server, extending Keystone\'s', function () {
    expect(app(PackageRegistry::class)->get('barker')->server)->toBe(BarkerServer::class)
        ->and(is_subclass_of(BarkerServer::class, Server::class))->toBeTrue();
});

it('lists the five protocol tools, flat, in a fixed order', function () {
    expect(array_keys(mcpTools()))->toBe(['search_catalog', 'lookup_catalog', 'get_product', 'search_locations', 'lookup_locations']);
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

it('serves no tool another package hooks onto every server', function () {
    app(McpHooks::class)
        ->tools(fn (): array => [new class extends Tool
        {
            protected string $name = 'hooked-tool';
        }])
        ->instructions(fn (): string => 'Hooked instructions.');

    expect(mcpTools())->not->toHaveKey('hooked-tool')
        ->and(mcpRequest('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->json('result.instructions'))
        ->toBe(__('barker::mcp.instructions'));
});

it('serves translatable instructions', function () {
    app('translator')->addLines(['mcp.instructions' => 'Translated instructions.'], 'en', 'barker');

    $response = mcpRequest('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);

    $response->assertOk()
        ->assertJsonPath('result.instructions', 'Translated instructions.')
        ->assertJsonPath('result.serverInfo.name', 'Barker');
});

it('serves the web transport at mcp.web.route with mcp.web.middleware', function () {
    $route = mcpRoute();

    expect($route)->not->toBeNull()
        ->and(app(Router::class)->gatherRouteMiddleware($route))->toContain(McpStatus::class)
        ->and($route?->gatherMiddleware())->toContain('barker.http:mcp', 'barker.mcp-status', 'barker.identity', 'barker.throttle')
        ->and(array_slice($route?->gatherMiddleware() ?? [], -4))->toBe(['barker.http:mcp', 'barker.mcp-status', 'barker.identity', 'barker.throttle'])
        ->and($route?->excludedMiddleware())->toContain(AddWwwAuthenticateHeader::class)
        ->and(app(Router::class)->gatherRouteMiddleware($route))->not->toContain(AddWwwAuthenticateHeader::class);
});

it('aliases the MCP status middleware', function () {
    expect(app(Router::class)->getMiddleware())->toHaveKey('barker.mcp-status', McpStatus::class);
});

it('follows mcp.web.route and mcp.web.enabled, and keeps the local transport off by default', function () {
    expect(Mcp::getLocalServer('barker'))->toBeNull();

    mcpRebootWith(['barker.mcp.web.route' => 'agents/ucp']);

    expect(mcpRoute('agents/ucp'))->not->toBeNull()
        ->and(mcpRoute())->toBeNull();

    mcpRebootWith(['barker.mcp.web.enabled' => false, 'barker.mcp.local.enabled' => true]);

    expect(mcpRoute())->toBeNull()
        ->and(Mcp::getLocalServer('barker'))->not->toBeNull();
});
