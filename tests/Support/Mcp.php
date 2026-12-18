<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;

/*
|--------------------------------------------------------------------------
| MCP helpers
|--------------------------------------------------------------------------
|
| JSON-RPC calls to Barker's MCP endpoint over the real web route, with
| the UCP arguments a platform sends, and the checks every MCP answer
| gets: the transport envelope, structuredContent against the operation's
| UCP response schema, and JSON-RPC errors against the UCP JSON-RPC error
| envelope.
|
|     $response = mcpCall('search_catalog', ['query' => 'boots']);
|     expectMcpResult($response, 'search_catalog');
|     expect(mcpStructured($response)['products'])->toHaveCount(1);
|
|     expectMcpError(mcpCall('lookup_catalog', ['ids' => []]), -32602, 'invalid_request', 400);
|
*/

/**
 * The MCP endpoint, as the profile advertises it.
 */
function mcpEndpoint(): string
{
    $route = config('barker.mcp.web.route', 'ucp/mcp');

    return rtrim((string) config('app.url'), '/').'/'.trim(is_string($route) ? $route : 'ucp/mcp', '/');
}

/**
 * The REST endpoint of the operation a tool runs.
 */
function mcpRestEndpoint(string $tool): string
{
    return CATALOG_TEST_ENDPOINT.match ($tool) {
        'search_catalog' => 'catalog/search',
        'lookup_catalog' => 'catalog/lookup',
        'get_product' => 'catalog/product',
        'search_locations' => 'locations/search',
        'lookup_locations' => 'locations/lookup',
        default => throw new RuntimeException("No UCP tool [{$tool}]."),
    };
}

/**
 * The `Authorization` header of a linked buyer on the MCP endpoint: as
 * `catalogBuyerHeaders()`, with a token issued for `barker-mcp`.
 *
 * @param  list<string>|null  $scopes
 * @return array{Authorization: string}
 */
function mcpBuyerHeaders(?array $scopes = null, ?string $accountId = 'ACME-1'): array
{
    return catalogBuyerHeaders($scopes, $accountId, mcpAudience());
}

/**
 * The resource identifier MCP tokens are issued for (`barker-mcp`).
 */
function mcpAudience(): string
{
    return app(Barker::class)->protectedResources()[Barker::MCP_RESOURCE]['resource'];
}

/**
 * POST one JSON-RPC request to the MCP endpoint; headers given win.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $headers
 */
function mcpRequest(string $method, array $params = [], array $headers = [], int|string $id = 1): TestResponse
{
    $body = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];

    if ($params !== []) {
        $body['params'] = $params;
    }

    return test()->postJson(mcpEndpoint(), $body, [...['Accept' => 'application/json, text/event-stream'], ...$headers]);
}

/**
 * The arguments of a UCP tool call: `meta["ucp-agent"].profile` (left
 * out when `$profile` is null) and the input under `catalog` or
 * `location`; `$meta` entries are added to `meta`.
 *
 * @param  array<string, mixed>  $input
 * @param  array<string, mixed>  $meta
 * @return array<string, mixed>
 */
function mcpArguments(string $tool, array $input, ?string $profile = AGENT_TEST_PROFILE, array $meta = []): array
{
    $agent = $profile === null ? [] : ['ucp-agent' => ['profile' => $profile]];

    return [
        'meta' => (object) [...$agent, ...$meta],
        mcpArgumentName($tool) => (object) $input,
    ];
}

/**
 * `catalog` for a catalog tool, `location` for a location tool.
 */
function mcpArgumentName(string $tool): string
{
    return Operation::from($tool)->isCatalog() ? 'catalog' : 'location';
}

/**
 * Call a UCP tool as a negotiated platform (the default platform profile
 * is faked); headers given win.
 *
 * @param  array<string, mixed>  $input
 * @param  array<string, string>  $headers
 */
function mcpCall(string $tool, array $input, array $headers = [], ?string $profile = AGENT_TEST_PROFILE): TestResponse
{
    fakePlatform();

    return mcpRequest('tools/call', ['name' => $tool, 'arguments' => mcpArguments($tool, $input, $profile)], $headers);
}

/**
 * The same operation over REST, as a negotiated platform: the input is
 * the body; headers given win.
 *
 * @param  array<string, mixed>  $input
 * @param  array<string, string>  $headers
 */
function mcpRestCall(string $tool, array $input, array $headers = []): TestResponse
{
    fakePlatform();

    return test()->postJson(mcpRestEndpoint($tool), $input, ucpHeaders($headers));
}

/**
 * The tools the server lists, by name, in order.
 *
 * @return array<string, array<string, mixed>>
 */
function mcpTools(): array
{
    $tools = mcpRequest('tools/list')->assertOk()->json('result.tools');

    return array_column(is_array($tools) ? $tools : [], null, 'name');
}

/**
 * A tool result's structuredContent.
 *
 * @return array<string, mixed>
 */
function mcpStructured(TestResponse $response): array
{
    $content = $response->json('result.structuredContent');

    Assert::assertIsArray($content, 'The MCP answer has no structuredContent: '.$response->getContent());

    return $content;
}

/**
 * The UCP response schema of a tool's success result.
 */
function mcpResponseSchema(string $tool): string
{
    return match ($tool) {
        'search_catalog' => 'shopping/catalog_search.json#/$defs/search_response',
        'lookup_catalog' => 'shopping/catalog_lookup.json#/$defs/lookup_response',
        'get_product' => 'shopping/catalog_lookup.json#/$defs/get_product_response',
        'search_locations' => 'common/location_search.json#/$defs/search_response',
        'lookup_locations' => 'common/location_lookup.json#/$defs/lookup_response',
        default => throw new RuntimeException("No UCP tool [{$tool}]."),
    };
}

/**
 * Assert a tool answered a result: HTTP 200, a valid MCP tools/call
 * response, `content[0].text` holding the same JSON as
 * `structuredContent`, which matches the operation's UCP response (or
 * the error envelope for a `ucp.status: "error"` outcome).
 */
function expectMcpResult(TestResponse $response, string $tool): void
{
    $response->assertOk();

    expect($response)->toMatchUcpSchema('transports/mcp_tool_call.json#/$defs/response');

    $structured = mcpStructured($response);

    expect($response->json('result.isError'))->toBeFalse()
        ->and($response->json('result.content.0.type'))->toBe('text')
        ->and(json_decode((string) $response->json('result.content.0.text'), true))->toEqual($structured)
        // Validated as sent, so `{}` stays an object.
        ->and(json_decode((string) $response->getContent(), false)->result->structuredContent)
        ->toMatchUcpSchema(($structured['ucp']['status'] ?? null) === 'error' ? 'common/types/error_response.json' : mcpResponseSchema($tool));
}

/**
 * Assert a JSON-RPC error: the UCP JSON-RPC error envelope, the code, the
 * HTTP status, and `data: {code, content, continue_url?, retry_after?,
 * messages?}` with `content` repeated as `message`.
 */
function expectMcpError(TestResponse $response, int $rpcCode, string $ucpCode, int $status): void
{
    expect($response)->toMatchUcpSchema('transports/jsonrpc.json#/$defs/error_response');

    $response->assertStatus($status)
        ->assertJsonPath('error.code', $rpcCode)
        ->assertJsonPath('error.data.code', $ucpCode)
        ->assertJsonMissingPath('result');

    $data = $response->json('error.data');

    expect(array_diff(array_keys($data), ['code', 'content', 'continue_url', 'retry_after', 'messages']))->toBe([])
        ->and($data['content'])->toBeString()->not->toBe('')
        ->and($response->json('error.message'))->toBe($data['content']);

    foreach ($data['messages'] ?? [] as $message) {
        expect($message)->toMatchUcpSchema('common/types/message_error.json');
    }
}

/**
 * The OpenRPC method of a tool in the vendored service document.
 *
 * @return array{document: array<string, mixed>, method: array<string, mixed>}
 */
function mcpOpenRpcMethod(string $tool): array
{
    $service = Operation::from($tool)->isCatalog() ? 'shopping' : 'common';
    $document = json_decode((string) file_get_contents(UCP_FIXTURES.'/services/'.$service.'/mcp.openrpc.json'), true, 512, JSON_THROW_ON_ERROR);

    foreach ($document['methods'] as $method) {
        if ($method['name'] === $tool) {
            return ['document' => $document, 'method' => $method];
        }
    }

    throw new RuntimeException("The OpenRPC document has no [{$tool}] method.");
}

/**
 * The JSON-RPC error code protocol-notes.md maps a UCP failure to.
 */
function mcpRpcCodeFor(string $ucpCode, int $status): int
{
    return match (true) {
        in_array($ucpCode, ['invalid_profile_url', 'profile_unreachable', 'profile_malformed', 'version_unsupported'], true) => -32001,
        in_array($ucpCode, ['digest_mismatch', 'algorithm_unsupported'], true) => -32600,
        $status === 400 => -32602,
        $status >= 500 && $status !== 503 => -32603,
        default => -32000,
    };
}

/**
 * Assert the MCP answer is the REST answer in MCP framing: a 200 body is
 * the result's structuredContent; an error envelope is a JSON-RPC error
 * with the same HTTP status, the mapped code, and the envelope's code,
 * content, continue_url, Retry-After and (for invalid params) messages in
 * `data`.
 */
function expectMcpParity(TestResponse $rest, TestResponse $mcp, string $tool): void
{
    if ($rest->getStatusCode() === 200) {
        expectMcpResult($mcp, $tool);
        expect(mcpStructured($mcp))->toEqual($rest->json());

        return;
    }

    expect($rest)->toMatchUcpSchema('common/types/error_response.json');

    $code = (string) $rest->json('messages.0.code');
    $rpcCode = mcpRpcCodeFor($code, $rest->getStatusCode());

    expectMcpError($mcp, $rpcCode, $code, $rest->getStatusCode());

    $retryAfter = $rest->headers->get('Retry-After');

    expect($mcp->json('error.data.content'))->toBe($rest->json('messages.0.content'))
        ->and($mcp->json('error.data.continue_url'))->toBe($rest->json('continue_url'))
        ->and($mcp->json('error.data.retry_after'))->toBe($retryAfter === null ? null : (int) $retryAfter)
        ->and($mcp->json('error.data.messages'))->toBe($rpcCode === -32602 ? $rest->json('messages') : null);
}

/**
 * An OpenRPC schema with its `#/components/schemas/*` refs replaced by
 * the components, so the remaining refs resolve against the vendored
 * schemas.
 *
 * @param  array<array-key, mixed>  $schema
 * @param  array<string, mixed>  $document
 * @return array<array-key, mixed>
 */
function mcpOpenRpcSchema(array $schema, array $document): array
{
    $ref = $schema['$ref'] ?? null;

    if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
        return mcpOpenRpcSchema($document['components']['schemas'][substr($ref, strlen('#/components/schemas/'))], $document);
    }

    return $schema;
}
