<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Mcp\Support\ToolSchemas;
use RefactorCircus\Barker\Protocol;

/*
 * AC 58: each tool publishes the OpenRPC method's params as its
 * inputSchema and its result as its outputSchema, every ref resolved,
 * from the package's own copy of the release documents.
 */

beforeEach(function () {
    config(['barker.locations.list' => [['id' => 'loc_a', 'name' => 'Store A']]]);
});

/**
 * Every `$ref` in a schema.
 *
 * @return list<string>
 */
function mcpSchemaRefs(mixed $schema): array
{
    if (! is_array($schema)) {
        return [];
    }

    $refs = isset($schema['$ref']) && is_string($schema['$ref']) ? [$schema['$ref']] : [];

    foreach ($schema as $value) {
        $refs = [...$refs, ...mcpSchemaRefs($value)];
    }

    return $refs;
}

it('publishes the OpenRPC params as the input schema', function (string $tool) {
    $published = mcpTools()[$tool]['inputSchema'];
    ['document' => $document, 'method' => $method] = mcpOpenRpcMethod($tool);
    $params = array_column($method['params'], null, 'name');

    expect($published['type'])->toBe('object')
        ->and($published['required'])->toBe(array_keys(array_filter($params, fn (array $param): bool => $param['required'] === true)))
        ->and($published['required'])->toBe(['meta', mcpArgumentName($tool)])
        ->and(array_keys($published['properties']))->toBe(array_keys($params))
        ->and(array_filter(mcpSchemaRefs($published), fn (string $ref): bool => ! str_starts_with($ref, '#/$defs/')))->toBe([]);

    foreach ($params as $name => $param) {
        $reference = mcpOpenRpcSchema($param['schema'], $document);

        expect($published['properties'][$name])->toMatchArray(array_intersect_key($reference, array_flip(['type', 'required'])));
    }
})->with(['search_catalog', 'lookup_catalog', 'get_product', 'search_locations', 'lookup_locations']);

it('publishes the OpenRPC result as the output schema', function (string $tool) {
    $published = mcpTools()[$tool]['outputSchema'];

    expect($published['type'])->toBe('object')
        ->and(array_filter(mcpSchemaRefs($published), fn (string $ref): bool => ! str_starts_with($ref, '#/$defs/')))->toBe([]);

    foreach (mcpSchemaRefs($published) as $ref) {
        expect($published['$defs'] ?? [])->toHaveKey(substr($ref, strlen('#/$defs/')));
    }
})->with(['search_catalog', 'lookup_catalog', 'get_product', 'search_locations', 'lookup_locations']);

it('accepts and refuses exactly what the OpenRPC schemas do', function (string $tool, string $part, mixed $value, bool $valid) {
    ['document' => $document, 'method' => $method] = mcpOpenRpcMethod($tool);
    $tools = mcpTools();

    [$published, $reference] = match ($part) {
        'result' => [$tools[$tool]['outputSchema'], mcpOpenRpcSchema($method['result']['schema'], $document)],
        default => [$tools[$tool]['inputSchema']['properties'][$part], mcpOpenRpcSchema(array_column($method['params'], null, 'name')[$part]['schema'], $document)],
    };

    expect(ucpSchemaErrors($value, $reference) === [])->toBe($valid)
        ->and(ucpSchemaErrors($value, $published) === [])->toBe($valid);
})->with(function (): iterable {
    $ucp = ['version' => Protocol::VERSION, 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]];
    $product = ['id' => 'p1', 'title' => 'Boots', 'description' => ['plain' => 'Boots'], 'price_range' => ['min' => ['amount' => 100, 'currency' => 'USD'], 'max' => ['amount' => 100, 'currency' => 'USD']], 'variants' => [['id' => 'v1', 'title' => 'Boots', 'description' => ['plain' => 'Boots'], 'price' => ['amount' => 100, 'currency' => 'USD']]]];
    $error = ['ucp' => ['version' => Protocol::VERSION, 'status' => 'error'], 'messages' => [['type' => 'error', 'code' => 'not_found', 'content' => 'nope', 'severity' => 'unrecoverable']]];

    yield 'meta with a profile' => ['search_catalog', 'meta', ['ucp-agent' => ['profile' => 'https://platform.example/profile']], true];
    yield 'meta without ucp-agent' => ['search_catalog', 'meta', ['other' => true], false];
    yield 'meta with a bad profile' => ['lookup_locations', 'meta', ['ucp-agent' => ['profile' => 5]], false];
    yield 'a search' => ['search_catalog', 'catalog', ['query' => 'boots', 'pagination' => ['limit' => 5]], true];
    yield 'a search with a bad limit' => ['search_catalog', 'catalog', ['query' => 'boots', 'pagination' => ['limit' => 'x']], false];
    yield 'a lookup' => ['lookup_catalog', 'catalog', ['ids' => ['p1']], true];
    yield 'a lookup without ids' => ['lookup_catalog', 'catalog', ['ids' => []], false];
    yield 'a product' => ['get_product', 'catalog', ['id' => 'p1', 'selected' => [['name' => 'Color', 'label' => 'Red']]], true];
    yield 'a product without id' => ['get_product', 'catalog', ['selected' => []], false];
    yield 'a location browse' => ['search_locations', 'location', (object) [], true];
    yield 'a location search with a bad distance' => ['search_locations', 'location', ['distance' => ['max' => 'far']], false];
    yield 'a location lookup' => ['lookup_locations', 'location', ['ids' => ['loc_a']], true];
    yield 'a location lookup without ids' => ['lookup_locations', 'location', (object) [], false];
    yield 'a search response' => ['search_catalog', 'result', ['ucp' => $ucp, 'products' => [$product], 'pagination' => ['has_next_page' => false]], true];
    yield 'a search response without products' => ['search_catalog', 'result', ['ucp' => $ucp], false];
    yield 'a product response' => ['get_product', 'result', ['ucp' => $ucp, 'product' => $product], true];
    yield 'a product error response' => ['get_product', 'result', $error, true];
    yield 'a product response with a bad price' => ['get_product', 'result', ['ucp' => $ucp, 'product' => [...$product, 'price_range' => 'cheap']], false];
    yield 'a location response' => ['lookup_locations', 'result', ['ucp' => $ucp, 'locations' => [['id' => 'loc_a', 'name' => 'Store A', 'inputs' => [['id' => 'loc_a']]]]], true];
    yield 'a location response with a bad location' => ['search_locations', 'result', ['ucp' => $ucp, 'locations' => [['name' => 'Store A']]], false];
});

it('builds from the package copy of the release, identical to the vendored one', function () {
    $root = ToolSchemas::defaultRoot();
    $files = iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)), false);

    expect($root)->toEndWith('/resources/ucp/'.Protocol::VERSION)
        ->and($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));

        expect(sha1_file($file->getPathname()))->toBe(sha1_file(UCP_FIXTURES.$relative), "The release copy of [{$relative}] differs from the vendored one.");
    }
});

it('publishes a recursive schema once under $defs', function () {
    $output = (new ToolSchemas)->output(Operation::SearchCatalog);
    $encoded = (string) json_encode($output);

    expect(array_keys((array) $output['$defs']))->toBe(['constraint_expression'])
        ->and($encoded)->toContain('"$ref":"#\/$defs\/constraint_expression"')
        ->and($encoded)->not->toContain('"$id"')
        ->and($encoded)->not->toContain('"$schema"');
});

it('names a missing release copy', function () {
    expect(fn (): ToolSchemas => new ToolSchemas('/nowhere'))->toThrow(LogicException::class, '/nowhere');
});

it('admits the UCP error envelope in every output schema', function (string $tool) {
    $error = ['ucp' => ['version' => Protocol::VERSION, 'status' => 'error'], 'messages' => [['type' => 'error', 'code' => 'capabilities_incompatible', 'content' => 'No.', 'severity' => 'unrecoverable']]];
    $output = mcpTools()[$tool]['outputSchema'];

    expect(ucpSchemaErrors(ucpJson($error), ucpJson($output)))->toBe([])
        ->and(ucpSchemaErrors(ucpJson(['ucp' => ['version' => Protocol::VERSION, 'status' => 'error']]), ucpJson($output)))->not->toBe([]);
})->with(['search_catalog', 'lookup_catalog', 'get_product', 'search_locations', 'lookup_locations']);

it('validates a capabilities_incompatible result against its tool\'s output schema', function (string $tool) {
    fakePlatform(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]], 'dev.ucp.common.location.lookup' => [['version' => Protocol::VERSION]]]);

    $response = mcpRequest('tools/call', ['name' => $tool, 'arguments' => mcpArguments($tool, ['query' => 'boots'])]);

    expect($response->json('result.structuredContent.messages.0.code'))->toBe('capabilities_incompatible')
        ->and(ucpSchemaErrors(json_decode((string) $response->getContent(), false)->result->structuredContent, ucpJson(mcpTools()[$tool]['outputSchema'])))->toBe([]);
})->with(['search_catalog', 'search_locations']);
