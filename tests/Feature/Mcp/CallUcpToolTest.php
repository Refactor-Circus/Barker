<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Identity\Support\BearerChallenge;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Signing\Support\ContentDigest;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;
use RefactorCircus\Barker\Mcp\Tools\SearchCatalogTool;
use RefactorCircus\Barker\Protocol;

/*
 * AC 59, and the MCP parts of AC 33, 34 and 47: tools/call over the real
 * web route. Results carry the REST body; protocol failures are JSON-RPC
 * errors with the protocol-notes codes and the matching HTTP status.
 */

beforeEach(function () {
    fakeCatalog()
        ->product('boots', title: 'Boots', price: 12000)
        ->product('socks', title: 'Socks', price: 900);
});

describe('results', function () {
    it('carries the REST body as structuredContent and as text', function () {
        $response = mcpCall('search_catalog', ['query' => 'boots']);

        expectMcpResult($response, 'search_catalog');
        expect(mcpStructured($response)['products'][0]['id'])->toBe('boots')
            ->and(mcpStructured($response)['ucp']['capabilities'])->toBe(['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]);
    });

    it('answers business outcomes as results', function (string $tool, array $input, ?Closure $arrange, string $code) {
        $arrange?->__invoke();

        $response = mcpCall($tool, $input);

        expectMcpResult($response, $tool);
        expect(array_column(mcpStructured($response)['messages'] ?? [], 'code'))->toContain($code);
    })->with([
        'unknown product' => ['get_product', ['id' => 'nope'], null, 'not_found'],
        'unknown lookup id' => ['lookup_catalog', ['ids' => ['boots', 'nope']], null, 'not_found'],
        'incompatible capability' => ['search_catalog', ['query' => 'boots'], fn () => fakePlatform(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]]), 'capabilities_incompatible'],
    ]);

    it('answers the 2026-07-28 framing too', function () {
        fakePlatform();

        $response = mcpRequest('tools/call', [
            'name' => 'search_catalog',
            'arguments' => mcpArguments('search_catalog', ['query' => 'boots']),
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []],
        ], ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'search_catalog']);

        $response->assertOk()->assertJsonPath('result.structuredContent.products.0.id', 'boots');
    });

    it('verifies a signature on the MCP HTTP request', function () {
        config(['barker.signatures.inbound' => 'required']);
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'search_catalog', 'arguments' => mcpArguments('search_catalog', ['query' => 'boots'])]];
        $headers = signedTestHeaders('POST', mcpEndpoint(), (string) json_encode($body), ['Content-Type' => 'application/json'], testSigningKeyPem());

        $signed = test()->postJson(mcpEndpoint(), $body, $headers);
        $tampered = test()->postJson(mcpEndpoint(), [...$body, 'id' => 2], $headers);

        expectMcpResult($signed, 'search_catalog');
        expectMcpError($tampered, -32600, 'digest_mismatch', 400);
    });

    it('writes the barker.request line for each call', function () {
        Log::spy();

        mcpCall('search_catalog', ['query' => 'boots'])->assertOk();

        Log::shouldHaveReceived('info')->with('barker.request', [
            'request_id' => '1',
            'profile_host' => 'platform.example',
            'operation' => 'search_catalog',
            'outcome' => 200,
        ]);
    });
});

describe('protocol failures', function () {
    it('answers each failure with its JSON-RPC code and HTTP status', function (Closure $arrange, Closure $call, int $rpcCode, string $code, int $status) {
        $arrange();

        expectMcpError($call(), $rpcCode, $code, $status);
    })->with([
        'no ucp-agent' => [fn () => null, fn () => mcpCall('search_catalog', ['query' => 'boots'], profile: null), -32001, 'invalid_profile_url', 400],
        'an http profile' => [fn () => null, fn () => mcpCall('search_catalog', ['query' => 'boots'], profile: 'http://platform.example/profile'), -32001, 'invalid_profile_url', 400],
        'meta not an object' => [fn () => fakePlatform(), fn () => mcpRequest('tools/call', ['name' => 'search_catalog', 'arguments' => ['meta' => 'x', 'catalog' => ['query' => 'boots']]]), -32001, 'invalid_profile_url', 400],
        'unreachable profile' => [fn () => [fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]), Http::fake([AGENT_TEST_PROFILE => Http::response('', 503)])], fn () => mcpCall('search_catalog', ['query' => 'boots']), -32001, 'profile_unreachable', 424],
        'malformed profile' => [fn () => [fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]), Http::fake([AGENT_TEST_PROFILE => Http::response('{"ucp":1}')])], fn () => mcpCall('search_catalog', ['query' => 'boots']), -32001, 'profile_malformed', 422],
        'another version' => [fn () => fakePlatform(version: '2026-01-11'), fn () => mcpCall('search_catalog', ['query' => 'boots']), -32001, 'version_unsupported', 422],
        'untrusted profile' => [fn () => config(['barker.agent.trust' => 'allowlist']), fn () => mcpCall('search_catalog', ['query' => 'boots']), -32000, 'profile_not_trusted', 403],
        'unsigned under required' => [fn () => config(['barker.signatures.inbound' => 'required']), fn () => mcpCall('search_catalog', ['query' => 'boots']), -32000, 'signature_missing', 401],
        'digest mismatch' => [fn () => null, fn () => mcpCall('search_catalog', ['query' => 'boots'], ['Content-Digest' => ContentDigest::create('{}')]), -32600, 'digest_mismatch', 400],
        'invalid params' => [fn () => null, fn () => mcpCall('lookup_catalog', ['ids' => []]), -32602, 'invalid_request', 400],
        'too many ids' => [fn () => null, fn () => mcpCall('lookup_catalog', ['ids' => array_map(fn (int $i): string => 'id-'.$i, range(1, 11))]), -32602, 'request_too_large', 400],
        'no catalog argument' => [fn () => fakePlatform(), fn () => mcpRequest('tools/call', ['name' => 'search_catalog', 'arguments' => ['meta' => ['ucp-agent' => ['profile' => AGENT_TEST_PROFILE]]]]), -32602, 'invalid_request', 400],
        'pricing down (AC 47)' => [fn () => fakePrices()->failWith(new PricingUnavailableException('ERP timeout')), fn () => mcpCall('search_catalog', ['query' => 'boots'], mcpBuyerHeaders()), -32000, 'pricing_unavailable', 503],
    ]);

    it('refuses arguments that are not an object as invalid params', function () {
        $response = mcpRequest('tools/call', ['name' => 'search_catalog', 'arguments' => ['a', 'b']]);

        expect($response)->toMatchUcpSchema('transports/jsonrpc.json#/$defs/error_response');
        $response->assertStatus(400)->assertJsonPath('error.code', -32602);
    });

    it('names each invalid field in data.messages', function () {
        $response = mcpCall('get_product', ['selected' => 'Red']);

        expectMcpError($response, -32602, 'invalid_request', 400);
        expect(array_column($response->json('error.data.messages'), 'path'))->toContain('$.id', '$.selected')
            ->and(array_unique(array_column($response->json('error.data.messages'), 'severity')))->toBe(['recoverable']);
    });

    it('points a missing argument at its member', function () {
        config(['barker.locations.list' => [['id' => 'loc_a', 'name' => 'Store A']]]);
        fakePlatform();

        $response = mcpRequest('tools/call', ['name' => 'search_locations', 'arguments' => ['meta' => ['ucp-agent' => ['profile' => AGENT_TEST_PROFILE]]]]);

        expectMcpError($response, -32602, 'invalid_request', 400);
        $response->assertJsonPath('error.data.messages.0.path', '$.location');
    });

    it('answers pricing_unavailable with retry_after and Retry-After, never public prices (AC 47)', function () {
        config(['barker.errors.retry_after' => 90]);
        fakePrices()->failWith(new TypeError('bad'));

        $response = mcpCall('lookup_catalog', ['ids' => ['boots']], mcpBuyerHeaders());

        expectMcpError($response, -32000, 'pricing_unavailable', 503);
        $response->assertJsonPath('error.data.retry_after', 90)->assertHeader('Retry-After', '90');
        expect((string) $response->getContent())->not->toContain('12000');
    });

    it('answers an unexpected failure with -32603 and HTTP 500, saying nothing of it', function () {
        Exceptions::fake();
        config(['barker.locations.list' => [['id' => 'loc_a', 'name' => 'Store A']]]);
        $source = app(LocationSource::class);

        app()->instance(LocationSource::class, new readonly class($source) implements LocationSource
        {
            public function __construct(private LocationSource $inner) {}

            public function all(): array
            {
                return $this->inner->all();
            }

            public function find(array $ids): array
            {
                throw new RuntimeException('secret database failure');
            }

            public function canProvide(Location $location, array $items): bool
            {
                return false;
            }

            public function serves(Location $location, array $target): bool
            {
                return false;
            }
        });

        $response = mcpCall('lookup_locations', ['ids' => ['loc_a']]);

        expectMcpError($response, -32603, 'internal_error', 500);
        expect((string) $response->getContent())->not->toContain('secret')->not->toContain('RuntimeException');
        Exceptions::assertReported(RuntimeException::class);
    });
});

describe('identity (AC 31, 32, 33)', function () {
    it('personalises only a linked buyer', function (string $policy, ?array $scopes, bool $buyer, ?string $audience, bool $linked) {
        config(['barker.identity.personalization.scopes' => $policy]);
        fakePrices(['boots-v1' => 9000]);
        fakeBuyer($buyer ? 'ACME-1' : null);
        $headers = $scopes === null ? [] : ['Authorization' => 'Bearer '.issueTestToken($scopes, testUser(), $audience ?? mcpAudience())];

        $response = mcpCall('search_catalog', ['query' => 'boots'], $headers);

        expectMcpResult($response, 'search_catalog');
        expect(mcpStructured($response)['products'][0]['variants'][0]['price']['amount'])->toBe($linked ? 9000 : 12000)
            ->and(mcpStructured($response)['products'][0]['variants'][0]['metadata']['test.shop.pricing']['basis'])->toBe($linked ? 'account' : 'public');
    })->with(function (): iterable {
        $search = UcpScope::CatalogSearch->value;
        $lookup = UcpScope::CatalogLookup->value;

        foreach ([true, false] as $buyer) {
            $who = $buyer ? 'with an account' : 'without an account';

            yield "no token, {$who}" => ['any_ucp', null, $buyer, null, false];

            foreach ([
                'any_ucp' => ['operation scope' => [[$search], true], 'other UCP scope' => [[$lookup], true], 'no UCP scope' => [['openid'], false]],
                'operation' => ['operation scope' => [[$search], true], 'other UCP scope' => [[$lookup], false], 'no UCP scope' => [['openid'], false]],
                'none' => ['operation scope' => [[$search], true], 'other UCP scope' => [[$lookup], true], 'no UCP scope' => [['openid'], true]],
            ] as $policy => $cases) {
                foreach ($cases as $case => [$scopes, $holds]) {
                    yield "{$policy}, {$case}, {$who}" => [$policy, $scopes, $buyer, null, $holds && $buyer];
                }
            }
        }
    });

    it('refuses a token for another audience with 401 identity_required and Barker\'s challenge', function (Closure $audience) {
        fakeBuyer();

        $response = mcpCall('search_catalog', ['query' => 'boots'], [
            'Authorization' => 'Bearer '.issueTestToken(UcpScope::values(), testUser(), $audience()),
        ]);

        expectMcpError($response, -32000, 'identity_required', 401);
        expect($response->headers->get('WWW-Authenticate'))
            ->toContain('error="invalid_token"')
            ->toContain('realm="'.app(BearerChallenge::class)->realm().'"')
            ->not->toContain('realm="mcp"');
    })->with([
        'the REST endpoint' => [fn (): ?string => null],
        'another resource' => [fn (): string => 'https://elsewhere.test'],
    ]);

    it('gates an operation listed in identity_linking.scopes', function () {
        config(['barker.identity_linking.scopes' => [UcpScope::CatalogLookup->value => []]]);

        $anonymous = mcpCall('lookup_catalog', ['ids' => ['boots']]);

        expectMcpError($anonymous, -32000, 'identity_required', 401);
        expect($anonymous->headers->get('WWW-Authenticate'))->toContain('Bearer realm=')->not->toContain('error=');
        expect(fakeCatalog()->resolves)->toBe([]);

        $scoped = mcpCall('lookup_catalog', ['ids' => ['boots']], ['Authorization' => 'Bearer '.issueTestToken([UcpScope::CatalogSearch->value], testUser(), mcpAudience())]);

        expectMcpError($scoped, -32000, 'insufficient_scope', 403);
        expect($scoped->headers->get('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="'.UcpScope::CatalogLookup->value.'"');
    });
});

describe('rate limits (AC 34)', function () {
    it('answers past the limit with -32000, data.retry_after and HTTP 429', function () {
        config(['barker.limits.per_minute' => 1]);

        mcpCall('search_catalog', ['query' => 'boots'])->assertOk()->assertHeader('RateLimit-Policy', '"barker";q=1;w=60');
        $response = mcpCall('search_catalog', ['query' => 'boots']);

        expectMcpError($response, -32000, 'rate_limited', 429);
        $response->assertJsonPath('id', 1)->assertHeader('Retry-After');
        expect($response->json('error.data.retry_after'))->toBe((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
    });
});

describe('in process', function () {
    it('answers laravel/mcp\'s own tools/call with a structured result or an isError result', function () {
        fakePlatform();
        $tool = app(SearchCatalogTool::class);
        $invoke = function (array $arguments) use ($tool): array {
            $arguments = json_decode((string) json_encode($arguments), true);
            app()->instance('mcp.request', new McpRequest($arguments));

            return (new ToolInvoker)->invoke($tool, new JsonRpcRequest(1, 'tools/call', ['name' => 'search_catalog', 'arguments' => $arguments]))->toArray();
        };

        $ok = $invoke(mcpArguments('search_catalog', ['query' => 'boots']));
        $refused = $invoke(mcpArguments('search_catalog', ['query' => 'boots'], profile: null));

        expect($ok['result']['structuredContent']['products'][0]['id'])->toBe('boots')
            ->and($ok['result']['isError'])->toBeFalse()
            ->and($refused['result']['isError'])->toBeTrue()
            ->and($refused['result']['content'][0]['text'])->toBe(__('barker::http.invalid_profile_url'));
    });
});
