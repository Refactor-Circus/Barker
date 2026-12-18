<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Keen\Facades\Keen;

/*
 * Barker is a public UCP surface for outside agents and platforms, and it
 * records no Keen history of its own: it never registers Keen's history
 * route on its REST surface nor its history tool on its MCP server, even
 * with `barker.keen.history.*` set on. The siblings it runs beside (Guardian
 * here) serve their own history under their own prefixes.
 */

/**
 * Barker's REST and MCP routes: its prefix, its discovery document and its
 * route names.
 *
 * @return list<Route>
 */
function barkerRoutes(): array
{
    return array_values(array_filter(
        app(Router::class)->getRoutes()->getRoutes(),
        fn (Route $route): bool => str_starts_with($route->uri(), 'ucp')
            || str_starts_with($route->uri(), '.well-known/ucp')
            || str_starts_with((string) $route->getName(), 'barker.'),
    ));
}

/**
 * Whether the route is Keen's history route.
 */
function isKeenHistoryRoute(Route $route): bool
{
    return str_starts_with($route->getActionName(), 'RefactorCircus\\Keen\\')
        || str_ends_with((string) $route->getName(), 'history.index');
}

const BARKER_HISTORY_TOOL = 'list-barker-history-tool';

it('serves no Keen history route or tool on Barker\'s surface', function () {
    expect(barkerRoutes())->not->toBeEmpty()
        ->and(array_filter(barkerRoutes(), isKeenHistoryRoute(...)))->toBeEmpty()
        ->and(array_keys(mcpTools()))->toBe(['search_catalog', 'lookup_catalog', 'get_product']);
});

it('serves none even with barker.keen.history.* on', function () {
    config(['barker.keen.history.routes' => true, 'barker.keen.history.mcp' => true]);
    app(Router::class)->setRoutes(new RouteCollection);
    (new BarkerServiceProvider(app()))->boot();
    app(Router::class)->getRoutes()->refreshNameLookups();

    expect(Keen::servesHistory('barker', 'routes'))->toBeTrue()
        ->and(array_filter(barkerRoutes(), isKeenHistoryRoute(...)))->toBeEmpty()
        ->and(array_keys(mcpTools()))->not->toContain(BARKER_HISTORY_TOOL)
        ->and(collect(app(Router::class)->getRoutes()->getRoutes())->filter(
            fn (Route $route): bool => isKeenHistoryRoute($route) && ($route->defaults['package'] ?? null) === 'barker',
        ))->toBeEmpty();
});
