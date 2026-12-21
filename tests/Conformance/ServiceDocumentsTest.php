<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Protocol;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * AC 67 / D-B12: Barker's REST surface is the one the vendored service
 * documents describe. Each Barker REST route is an operation of the
 * shopping or common rest.openapi.json (method, prefixed path and
 * operationId), each in-scope operation of those documents and of the
 * mcp.openrpc.json documents is served, and every service and capability
 * the business profile advertises validates and points at a real route
 * and a vendored document.
 */

beforeEach(function () {
    // Locations are served, and advertised, once there is one.
    config(['barker.locations.list' => [['id' => 'loc_a', 'name' => 'Store A']]]);
});

/**
 * The operations a vendored service document defines, by operationId or
 * method name: `{method, path}` for OpenAPI, `{method: 'TOOL'}` for
 * OpenRPC.
 *
 * @return array<string, array{service: string, method: string, path: string, operation: array<string, mixed>, document: array<string, mixed>}>
 */
function conformanceDocumentedOperations(string $file): array
{
    $operations = [];

    foreach (['shopping' => Protocol::SHOPPING_SERVICE, 'common' => Protocol::COMMON_SERVICE] as $folder => $service) {
        $document = json_decode((string) file_get_contents(UCP_FIXTURES."/services/{$folder}/{$file}"), true, 512, JSON_THROW_ON_ERROR);

        foreach ($document['paths'] ?? [] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                if (is_array($operation) && isset($operation['operationId'])) {
                    $operations[$operation['operationId']] = ['service' => $service, 'method' => strtoupper($method), 'path' => $path, 'operation' => $operation, 'document' => $document];
                }
            }
        }

        foreach ($document['methods'] ?? [] as $method) {
            $operations[$method['name']] = ['service' => $service, 'method' => 'TOOL', 'path' => '', 'operation' => $method, 'document' => $document];
        }
    }

    return $operations;
}

/**
 * Whether a documented operation is outside v0.1: carts, checkout and
 * orders are later phases.
 */
function conformanceIsDeferred(string $operationId): bool
{
    return (bool) preg_match('/_(cart|checkout|order)$/', $operationId);
}

/**
 * Barker's REST operation routes: those carrying the negotiated operation.
 *
 * @return list<Route>
 */
function conformanceRestRoutes(): array
{
    return array_values(array_filter(
        app(Router::class)->getRoutes()->getRoutes(),
        fn (Route $route): bool => is_string($route->defaults[Negotiate::OPERATION] ?? null),
    ));
}

/**
 * The route a request to the URL would reach, or null.
 */
function conformanceRouteFor(string $method, string $url): ?Route
{
    try {
        return app(Router::class)->getRoutes()->match(Request::create($url, $method));
    } catch (NotFoundHttpException) {
        return null;
    }
}

/**
 * The vendored file a `https://ucp.dev/{VERSION}/...` URL names.
 */
function conformanceVendoredPath(string $url): string
{
    $base = Protocol::BASE_URL.'/'.Protocol::VERSION.'/';

    expect($url)->toStartWith($base);

    return UCP_FIXTURES.'/'.substr($url, strlen($base));
}

/**
 * An OpenAPI parameter, its `#/components/parameters/*` ref resolved.
 *
 * @param  array<string, mixed>  $parameter
 * @param  array<string, mixed>  $document
 * @return array<string, mixed>
 */
function conformanceOpenApiParameter(array $parameter, array $document): array
{
    $ref = $parameter['$ref'] ?? null;

    return is_string($ref) && str_starts_with($ref, '#/components/parameters/')
        ? $document['components']['parameters'][substr($ref, strlen('#/components/parameters/'))]
        : $parameter;
}

it('maps each Barker REST route to its OpenAPI operation', function () {
    $documented = conformanceDocumentedOperations('rest.openapi.json');
    $prefix = trim((string) config('barker.routes.prefix'), '/');
    $routes = conformanceRestRoutes();

    expect($routes)->toHaveCount(count(Operation::cases()));

    foreach ($routes as $route) {
        $operationId = $route->defaults[Negotiate::OPERATION];

        expect($documented)->toHaveKey($operationId);

        ['service' => $service, 'method' => $method, 'path' => $path, 'operation' => $operation, 'document' => $document] = $documented[$operationId];
        $parameters = array_column(array_map(
            fn (array $parameter): array => conformanceOpenApiParameter($parameter, $document),
            $operation['parameters'],
        ), null, 'name');

        expect($route->methods())->toContain($method)
            ->and($route->uri())->toBe(ltrim($prefix.$path, '/'))
            ->and($service)->toBe(Operation::from($operationId)->service())
            ->and($parameters['UCP-Agent'] ?? null)->toMatchArray(['in' => 'header', 'required' => true])
            ->and($parameters['Request-Id'] ?? null)->toMatchArray(['in' => 'header', 'required' => true]);
    }
});

it('serves every in-scope operation of the REST service documents', function () {
    $served = array_map(fn (Route $route): string => $route->defaults[Negotiate::OPERATION], conformanceRestRoutes());

    foreach (conformanceDocumentedOperations('rest.openapi.json') as $operationId => ['method' => $method, 'path' => $path]) {
        if (conformanceIsDeferred($operationId)) {
            continue;
        }

        expect(Operation::tryFrom($operationId))->not->toBeNull("[{$operationId}] is neither a v0.1 operation nor deferred.")
            ->and($served)->toContain($operationId)
            ->and(conformanceRouteFor($method, CATALOG_TEST_ENDPOINT.ltrim($path, '/'))?->defaults[Negotiate::OPERATION] ?? null)->toBe($operationId);
    }
});

it('serves every in-scope method of the MCP service documents as a tool', function () {
    $tools = array_keys(mcpTools());

    foreach (array_keys(conformanceDocumentedOperations('mcp.openrpc.json')) as $name) {
        if (conformanceIsDeferred($name)) {
            continue;
        }

        expect(Operation::tryFrom($name))->not->toBeNull("[{$name}] is neither a v0.1 operation nor deferred.")
            ->and($tools)->toContain($name);
    }

    expect($tools)->toEqualCanonicalizing(array_column(Operation::cases(), 'value'));
});

it('advertises services that validate and resolve to Barker routes', function () {
    $documented = conformanceDocumentedOperations('rest.openapi.json');
    $services = test()->get('/.well-known/ucp')->assertOk()->json('ucp.services');

    expect(array_keys($services))->toEqualCanonicalizing([Protocol::SHOPPING_SERVICE, Protocol::COMMON_SERVICE]);

    foreach ($services as $name => $entries) {
        expect(array_column($entries, 'transport'))->toEqualCanonicalizing(['rest', 'mcp']);

        foreach ($entries as $entry) {
            expect($entry)->toMatchUcpSchema('service.json#/$defs/business_schema')
                ->and($entry['version'])->toBe(Protocol::VERSION)
                ->and(conformanceVendoredPath($entry['schema']))->toBeFile()
                ->and(basename($entry['schema']))->toBe($entry['transport'] === 'rest' ? 'rest.openapi.json' : 'mcp.openrpc.json');

            if ($entry['transport'] === 'mcp') {
                expect(conformanceRouteFor('POST', $entry['endpoint']))->not->toBeNull("The MCP endpoint [{$entry['endpoint']}] has no route.")
                    ->and($entry['endpoint'])->toBe(mcpEndpoint());

                continue;
            }

            foreach ($documented as $operationId => ['service' => $service, 'method' => $method, 'path' => $path]) {
                if ($service !== $name || conformanceIsDeferred($operationId)) {
                    continue;
                }

                expect(conformanceRouteFor($method, rtrim($entry['endpoint'], '/').$path)?->defaults[Negotiate::OPERATION] ?? null)
                    ->toBe($operationId, "{$name} REST: {$method} {$entry['endpoint']}{$path} does not reach [{$operationId}].");
            }
        }
    }
});

it('advertises capabilities that validate against their vendored schemas', function () {
    $profile = json_decode((string) test()->get('/.well-known/ucp')->assertOk()->getContent(), false, 512, JSON_THROW_ON_ERROR);
    $implemented = array_values(array_unique([...array_map(fn (Operation $operation): string => $operation->capability(), Operation::cases()), 'dev.ucp.common.identity_linking']));

    expect(array_keys((array) $profile->ucp->capabilities))->toEqualCanonicalizing($implemented);

    foreach ((array) $profile->ucp->capabilities as $name => $entries) {
        foreach ($entries as $entry) {
            $file = conformanceVendoredPath($entry->schema);
            $definitions = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['$defs'] ?? [];

            expect($entry)->toMatchUcpSchema('capability.json#/$defs/business_schema')
                ->and($entry->version)->toBe(Protocol::VERSION)
                ->and($file)->toBeFile();

            // A capability that defines its own business entry (identity
            // linking's config) is held to it as well.
            if (isset($definitions[$name]['business_schema'])) {
                expect($entry)->toMatchUcpSchema(substr($file, strlen(UCP_FIXTURES.'/schemas/'))."#/\$defs/{$name}/business_schema");
            }
        }
    }
});
