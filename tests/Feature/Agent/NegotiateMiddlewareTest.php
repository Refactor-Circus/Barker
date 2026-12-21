<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Agent\Data\AgentHeader;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Agent\Support\Negotiator;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyType;
use RefactorCircus\Barker\Domains\Signing\Support\ContentDigest;
use RefactorCircus\Barker\Protocol;

const NEGOTIATE_URI = 'https://shop.test/ucp/negotiate-test';

beforeEach(function () {
    $describe = function (Request $request): array {
        $negotiated = Negotiator::negotiated($request);

        return [
            'ucp' => $negotiated?->responseUcp(),
            'negotiated' => $negotiated?->isNegotiated(),
            'platform' => Negotiator::platform($request)?->host(),
            'verified' => Negotiator::signatureVerified($request),
            'bound' => app(Negotiator::NEGOTIATED) === $negotiated,
        ];
    };

    protocolRoute('/ucp/negotiate-test', $describe, ['barker.http', 'barker.identity', 'barker.negotiate:search_catalog']);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function negotiatePost(array $body = ['query' => 'boots'], array $headers = []): TestResponse
{
    return test()->postJson(NEGOTIATE_URI, $body, [...ucpHeaders(), ...$headers]);
}

/**
 * POST signed with the PEM (the test key by default), as a platform would.
 *
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function signedNegotiatePost(array $body = ['query' => 'boots'], array $headers = [], ?string $pem = null, ?string $kid = null): TestResponse
{
    $pem ??= testSigningKeyPem();
    $headers = [...ucpHeaders(), 'Content-Type' => 'application/json', ...$headers];

    return test()->postJson(NEGOTIATE_URI, $body, signedTestHeaders('POST', NEGOTIATE_URI, (string) json_encode($body), $headers, $pem, $kid));
}

/**
 * A second EC key, unknown to the platform profile.
 */
function otherSigningKeyPem(): string
{
    static $pem = null;

    return $pem ??= SigningKey::generatePem(KeyType::Ec);
}

function profileFetches(): int
{
    return Http::recorded(fn (ClientRequest $request): bool => $request->url() === AGENT_TEST_PROFILE)->count();
}

function expectEnvelope(TestResponse $response, int $status, string $code): void
{
    $response->assertStatus($status)->assertJsonPath('messages.0.code', $code);
    expect($response)->toMatchUcpSchema('common/types/error_response.json');
}

it('negotiates a request and hands the result to the route', function () {
    fakePlatform();

    negotiatePost()->assertOk()->assertExactJson([
        'ucp' => ['version' => Protocol::VERSION, 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]],
        'negotiated' => true,
        'platform' => 'platform.example',
        'verified' => false,
        'bound' => true,
    ]);
});

it('takes the operation from the route default', function () {
    fakePlatform(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]]);
    Route::post('/ucp/default-op', fn (Request $request): array => Negotiator::negotiated($request)?->responseUcp() ?? [])
        ->middleware(['barker.http', 'barker.negotiate'])
        ->defaults(Negotiate::OPERATION, 'get_product');

    test()->postJson('https://shop.test/ucp/default-op', ['id' => 'p1'], ucpHeaders())
        ->assertOk()
        ->assertJsonPath('capabilities', ['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]]);
});

it('requires UCP-Agent', function () {
    Http::fake();

    expectEnvelope(negotiatePost(headers: ['UCP-Agent' => '']), 400, 'invalid_profile_url');
    expectEnvelope(test()->postJson(NEGOTIATE_URI, ['query' => 'boots'], ['Request-Id' => 'r1']), 400, 'invalid_profile_url');
    expectEnvelope(negotiatePost(headers: ['UCP-Agent' => 'profile="http://platform.example/ucp"']), 400, 'invalid_profile_url');

    Http::assertNothingSent();
});

it('lets an unnegotiated caller through while agent.required is off', function () {
    config(['barker.agent.required' => false]);

    test()->postJson(NEGOTIATE_URI, ['query' => 'boots'], ['Request-Id' => 'r1'])
        ->assertOk()
        ->assertJsonPath('negotiated', false)
        ->assertJsonPath('platform', null)
        ->assertJsonPath('ucp.capabilities', ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]);

    // A header that is sent must still be valid.
    expectEnvelope(negotiatePost(headers: ['UCP-Agent' => 'nonsense']), 400, 'invalid_profile_url');
});

it('answers the profile failures in the envelope', function (Closure $arrange, int $status, string $code) {
    $arrange();

    expectEnvelope(negotiatePost(), $status, $code);
})->with([
    'unreachable' => [fn () => [fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]), Http::fake([AGENT_TEST_PROFILE => Http::response('', 503)])], 424, 'profile_unreachable'],
    'private address' => [fn () => [fakeHostResolver(['platform.example' => ['10.1.2.3']]), Http::fake()], 424, 'profile_unreachable'],
    'malformed' => [fn () => [fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]), Http::fake([AGENT_TEST_PROFILE => Http::response('{"ucp":1}')])], 422, 'profile_malformed'],
    'version' => [fn () => fakePlatform(version: '2026-01-11'), 422, 'version_unsupported'],
    'not trusted' => [fn () => [config(['barker.agent.trust' => 'allowlist']), fakePlatform()], 403, 'profile_not_trusted'],
]);

it('answers discovery_throttled with Retry-After', function () {
    config(['barker.agent.async_discovery' => true]);
    fakePlatform();

    $response = negotiatePost();

    expectEnvelope($response, 503, 'discovery_pending');
    $response->assertHeader('Retry-After', '2');
});

it('answers capabilities_incompatible with HTTP 200 without running the route', function () {
    config(['barker.continue_urls.catalog' => 'https://shop.test/catalog']);
    fakePlatform(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]]);

    $response = negotiatePost()->assertOk();

    expect($response)->toMatchUcpSchema('common/types/error_response.json');
    $response->assertJsonPath('ucp.status', 'error')
        ->assertJsonPath('messages.0.code', 'capabilities_incompatible')
        ->assertJsonPath('messages.0.severity', 'unrecoverable')
        ->assertJsonPath('continue_url', 'https://shop.test/catalog')
        ->assertJsonMissingPath('negotiated');
    expect($response->getContent())->toContain('"capabilities":{}');
});

describe('signatures', function () {
    it('verifies a signed request against the profile keys', function () {
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);

        signedNegotiatePost()->assertOk()->assertJsonPath('verified', true);
    });

    it('refuses a bad signature', function () {
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);
        $other = otherSigningKeyPem();

        expectEnvelope(signedNegotiatePost(pem: $other, kid: publicJwkFor(testSigningKeyPem())['kid']), 401, 'signature_invalid');
    });

    it('refuses a signature that does not cover UCP-Agent', function () {
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);
        $body = ['query' => 'boots'];
        $headers = signedTestHeaders('POST', NEGOTIATE_URI, (string) json_encode($body), [...ucpHeaders(), 'Content-Type' => 'application/json'], testSigningKeyPem(), components: ['@method', '@authority', '@path', 'content-digest', 'content-type']);

        expectEnvelope(test()->postJson(NEGOTIATE_URI, $body, $headers), 401, 'signature_invalid');
    });

    it('refetches the profile once for an unknown keyid', function () {
        $jwk = publicJwkFor(testSigningKeyPem());
        fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
        Http::fakeSequence(AGENT_TEST_PROFILE)
            ->push(platformProfileBody(keys: []), 200, ['Cache-Control' => 'max-age=300'])
            ->push(platformProfileBody(keys: [$jwk]), 200, ['Cache-Control' => 'max-age=300']);

        negotiatePost()->assertOk();
        signedNegotiatePost()->assertOk()->assertJsonPath('verified', true);

        expect(profileFetches())->toBe(2);
    });

    it('refetches at most once per 60 seconds per origin', function () {
        fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
        Http::fake([AGENT_TEST_PROFILE => Http::response(platformProfileBody(keys: []), 200, ['Cache-Control' => 'max-age=300'])]);

        expectEnvelope(signedNegotiatePost(), 401, 'key_not_found');
        expectEnvelope(signedNegotiatePost(), 401, 'key_not_found');
        expect(profileFetches())->toBe(2);

        $this->travel(61)->seconds();

        expectEnvelope(signedNegotiatePost(), 401, 'key_not_found');
        expect(profileFetches())->toBe(3);
    });

    it('requires a signature in required mode', function () {
        config(['barker.signatures.inbound' => 'required']);
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);

        expectEnvelope(negotiatePost(), 401, 'signature_missing');
        signedNegotiatePost()->assertOk()->assertJsonPath('verified', true);
    });

    it('refuses a body that does not match its Content-Digest', function (string $mode) {
        config(['barker.signatures.inbound' => $mode]);
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);

        expectEnvelope(negotiatePost(headers: ['Content-Digest' => ContentDigest::create('{"query":"other"}')]), 400, 'digest_mismatch');
    })->with(['off', 'optional']);

    it('accepts a matching digest and ignores unknown digest algorithms', function () {
        fakePlatform();

        negotiatePost(headers: ['Content-Digest' => ContentDigest::create((string) json_encode(['query' => 'boots']))])->assertOk();
        negotiatePost(headers: ['Content-Digest' => 'md5=:AAAA:'])->assertOk();
    });

    it('ignores signatures while inbound is off', function () {
        config(['barker.signatures.inbound' => 'off']);
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);

        signedNegotiatePost(pem: otherSigningKeyPem(), kid: publicJwkFor(testSigningKeyPem())['kid'])
            ->assertOk()
            ->assertJsonPath('verified', false);
    });
});

describe('identity binding', function () {
    beforeEach(function () {
        fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);
    });

    function boundPost(bool $signed = false): TestResponse
    {
        $headers = ['Authorization' => 'Bearer '.issueTestToken([UcpScope::CatalogSearch->value])];

        return $signed ? signedNegotiatePost(headers: $headers) : negotiatePost(headers: $headers);
    }

    it('refuses a mapped client acting for another profile', function () {
        config(['barker.identity.binding.clients' => ['platform-client' => ['other.example']]]);

        expectEnvelope(boundPost(), 403, 'profile_not_trusted');
    });

    it('accepts a mapped client acting for its profile', function () {
        config(['barker.identity.binding.clients' => ['platform-client' => [AGENT_TEST_PROFILE]]]);

        boundPost()->assertOk();
    });

    it('lets unmapped clients through in registered mode, and not in strict mode', function () {
        boundPost()->assertOk();

        config(['barker.identity.binding.mode' => 'strict']);
        expectEnvelope(boundPost(), 403, 'profile_not_trusted');
    });

    it('skips the check in off mode', function () {
        config(['barker.identity.binding.mode' => 'off', 'barker.identity.binding.clients' => ['platform-client' => ['other.example']]]);

        boundPost()->assertOk();
    });

    it('takes a verified signature as the binding', function () {
        config(['barker.identity.binding.mode' => 'strict']);

        boundPost(signed: true)->assertOk()->assertJsonPath('verified', true);
    });
});

describe('the request log', function () {
    it('writes one barker.request line per request', function () {
        Log::spy();
        fakePlatform();

        negotiatePost()->assertOk();

        Log::shouldHaveReceived('info')->once()->with('barker.request', [
            'request_id' => 'req-test-1',
            'profile_host' => 'platform.example',
            'operation' => 'search_catalog',
            'outcome' => 200,
        ]);
    });

    it('logs refusals with their status, and never the body', function () {
        Log::spy();
        fakePlatform(version: '2026-01-11');

        negotiatePost(['query' => 'secret-query-text'])->assertStatus(422);

        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context): bool {
            return $message === 'barker.request'
                && $context === ['request_id' => 'req-test-1', 'profile_host' => 'platform.example', 'operation' => 'search_catalog', 'outcome' => 422]
                && ! str_contains((string) json_encode($context), 'secret-query-text');
        });
    });

    it('logs a refused header without a host', function () {
        Log::spy();
        Http::fake();

        negotiatePost(headers: ['UCP-Agent' => 'nope'])->assertStatus(400);

        Log::shouldHaveReceived('info')->once()->with('barker.request', [
            'request_id' => 'req-test-1',
            'profile_host' => null,
            'operation' => 'search_catalog',
            'outcome' => 400,
        ]);
    });
});

it('reads the profile host of a header', function () {
    expect(AgentHeader::host(AgentHeader::parse(agentHeader())))->toBe('platform.example');
});
