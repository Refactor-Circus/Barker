<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Protocol;

/*
 * AC 66 / D-B12: every v0.1 operation, on both transports, answers what
 * the vendored UCP 2026-08-25 documents describe. REST requests and
 * responses validate against the operation's schemas in rest.openapi.json,
 * MCP arguments and results against the method's in mcp.openrpc.json, and
 * representative failures against the error envelopes of each transport.
 */

beforeEach(function () {
    $this->freezeTime();

    fakeCatalog()
        ->product('boots', title: 'Boots', price: 12000, categories: ['footwear'])
        ->product('tee', title: 'Tee', variants: [
            ['id' => 'tee-blue', 'price' => 2500, 'options' => ['Color' => 'Blue']],
            ['id' => 'tee-red', 'price' => 2600, 'options' => ['Color' => 'Red']],
        ], options: ['Color' => ['Blue', 'Red']]);

    config(['barker.locations.list' => [
        ['id' => 'loc_a', 'name' => 'Store A', 'geo' => ['latitude' => 40.7, 'longitude' => -74.01], 'amenities' => ['dev.ucp.amenity.parking' => ['description' => 'Parking']]],
        ['id' => 'loc_b', 'name' => 'Store B', 'geo' => ['latitude' => 34.05, 'longitude' => -118.25]],
    ]]);
});

dataset('v0.1 operations', [
    'search_catalog' => ['search_catalog', ['query' => 'boots', 'pagination' => ['limit' => 1]]],
    'lookup_catalog' => ['lookup_catalog', ['ids' => ['boots', 'tee-red', 'nope']]],
    'get_product' => ['get_product', ['id' => 'tee', 'selected' => [['name' => 'Color', 'label' => 'Red']]]],
    'search_locations' => ['search_locations', ['query' => 'store', 'pagination' => ['limit' => 1]]],
    'lookup_locations' => ['lookup_locations', ['ids' => ['loc_b', 'nope']]],
]);

/**
 * The vendored service document (`rest.openapi.json` or
 * `mcp.openrpc.json`) of the service an operation belongs to.
 *
 * @return array<string, mixed>
 */
function conformanceServiceDocument(Operation $operation, string $file): array
{
    $service = $operation->isCatalog() ? 'shopping' : 'common';

    return json_decode((string) file_get_contents(UCP_FIXTURES."/services/{$service}/{$file}"), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The OpenAPI operation with the operationId, in its service's document.
 *
 * @return array<string, mixed>
 */
function conformanceOpenApiOperation(string $tool): array
{
    $document = conformanceServiceDocument(Operation::from($tool), 'rest.openapi.json');

    foreach ($document['paths'] as $operations) {
        foreach ($operations as $operation) {
            if (is_array($operation) && ($operation['operationId'] ?? null) === $tool) {
                return $operation;
            }
        }
    }

    throw new RuntimeException("The OpenAPI document has no [{$tool}] operation.");
}

/**
 * An OpenAPI body schema, its `#/components/schemas/*` ref resolved.
 *
 * @param  array<string, mixed>  $content
 * @return array<array-key, mixed>
 */
function conformanceOpenApiBody(array $content, string $tool): array
{
    return mcpOpenRpcSchema($content['content']['application/json']['schema'], conformanceServiceDocument(Operation::from($tool), 'rest.openapi.json'));
}

it('answers every operation on REST as its OpenAPI operation describes', function (string $tool, array $input) {
    $operation = conformanceOpenApiOperation($tool);

    expect($input)->toMatchUcpSchema(conformanceOpenApiBody($operation['requestBody'], $tool));

    $response = mcpRestCall($tool, $input)->assertOk();

    expect($response->json('ucp.status'))->not->toBe('error')
        ->and($response)->toMatchUcpSchema(conformanceOpenApiBody($operation['responses']['200'], $tool));
})->with('v0.1 operations');

it('answers every operation on MCP as its OpenRPC method describes', function (string $tool, array $input) {
    ['document' => $document, 'method' => $method] = mcpOpenRpcMethod($tool);
    $arguments = mcpArguments($tool, $input);

    foreach ($method['params'] as $param) {
        expect($arguments)->toHaveKey($param['name'])
            ->and($arguments[$param['name']])->toMatchUcpSchema(mcpOpenRpcSchema($param['schema'], $document));
    }

    $response = mcpCall($tool, $input);

    expectMcpResult($response, $tool);

    expect(mcpStructured($response)['ucp']['status'] ?? null)->not->toBe('error')
        ->and(json_decode((string) $response->getContent(), false)->result->structuredContent)
        ->toMatchUcpSchema(mcpOpenRpcSchema($method['result']['schema'], $document));
})->with('v0.1 operations');

it('answers the same operation the same on both transports', function (string $tool, array $input) {
    expectMcpParity(mcpRestCall($tool, $input), mcpCall($tool, $input), $tool);
})->with('v0.1 operations');

it('answers a failure with the error envelope of each transport', function (string $tool, array $input, Closure $arrange, string $code, int $status) {
    $arrange();

    $rest = mcpRestCall($tool, $input);
    $mcp = mcpCall($tool, $input);

    expect($rest)->toMatchUcpSchema('common/types/error_response.json');

    $rest->assertStatus($status)
        ->assertJsonPath('ucp.status', 'error')
        ->assertJsonPath('messages.0.code', $code);

    if ($status === 200) {
        expectMcpResult($mcp, $tool);
        expect(mcpStructured($mcp))->toEqual($rest->json());

        return;
    }

    expectMcpError($mcp, mcpRpcCodeFor($code, $status), $code, $status);
    expectMcpParity($rest, $mcp, $tool);
})->with([
    'negotiation: an unsupported version' => ['search_catalog', ['query' => 'boots'], fn () => fakePlatform(version: '2020-01-01'), 'version_unsupported', 422],
    'negotiation: a missing capability' => ['search_locations', [], fn () => fakePlatform(['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]), 'capabilities_incompatible', 200],
    'validation: lookup without ids' => ['lookup_catalog', ['ids' => []], fn () => null, 'invalid_request', 400],
    'validation: a bad location page' => ['search_locations', ['pagination' => ['limit' => 'many']], fn () => null, 'invalid_request', 400],
    'not_found: an unknown product' => ['get_product', ['id' => 'nope'], fn () => null, 'not_found', 200],
    'signature: unsigned while signatures are required' => ['lookup_locations', ['ids' => ['loc_a']], fn () => config(['barker.signatures.inbound' => 'required']), 'signature_missing', 401],
]);

it('serves the business profile as the profile schema describes', function () {
    $response = test()->get('/.well-known/ucp')->assertOk();

    expect(json_decode((string) $response->getContent(), false))->toMatchUcpSchema('profile.json#/$defs/business_schema');
});
