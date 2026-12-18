<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Identity\Contracts\IdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\ResolveIdentity;
use RefactorCircus\Barker\Integrations\Guardian\GuardianIdentityResolver;
use RefactorCircus\Guardian\Domains\ResourceServer\Contracts\RevokedAccessTokens;
use Workbench\App\Models\User;

const IDENTITY_REST_CHALLENGE = 'Bearer realm="https://shop.test", error="invalid_token", resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp"';

beforeEach(function () {
    $describe = function (Request $request): array {
        $identity = ResolveIdentity::identity($request);

        return [
            'identity' => $identity === null ? null : [
                'user' => $identity->user?->getAuthIdentifier(),
                'scopes' => $identity->scopes,
                'client_id' => $identity->clientId,
                'issuer' => $identity->issuer,
                'resource' => $identity->resourceKey,
            ],
            'bound' => app(ResolveIdentity::ATTRIBUTE) === $identity,
        ];
    };

    protocolRoute('/ucp/identity-test', $describe, ['barker.http', 'barker.identity']);
    protocolRoute('/ucp/mcp/identity-test', $describe, ['barker.http:mcp', 'barker.identity']);
    fakeIdentityIssuer();
});

function identityPost(?string $token, string $uri = '/ucp/identity-test'): TestResponse
{
    return protocolPost($uri, ['query' => 'boots'], $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
}

it('resolves through Guardian while the integration is on', function () {
    expect(app(IdentityResolver::class))->toBeInstanceOf(GuardianIdentityResolver::class);
});

it('lets a request without a token through as public', function () {
    identityPost(null)->assertOk()->assertExactJson(['identity' => null, 'bound' => true]);
});

it('accepts a buyer\'s token and resolves the user', function () {
    $user = testUser();

    identityPost(issueTestToken([UcpScope::CatalogSearch->value], $user))
        ->assertOk()
        ->assertJsonPath('identity.user', $user->getKey())
        ->assertJsonPath('identity.scopes', [UcpScope::CatalogSearch->value])
        ->assertJsonPath('identity.client_id', 'platform-client')
        ->assertJsonPath('identity.issuer', 'https://as.test')
        ->assertJsonPath('identity.resource', 'barker-rest')
        ->assertJsonPath('bound', true);
});

it('accepts a client-credentials token as an identity without a user', function () {
    identityPost(issueTestToken([UcpScope::CatalogSearch->value]))
        ->assertOk()
        ->assertJsonPath('identity.user', null)
        ->assertJsonPath('identity.client_id', 'platform-client');
});

it('accepts a token from Guardian\'s own issuer', function () {
    identityPost(issueTestToken([], testUser(), claims: ['iss' => 'https://shop.test']))->assertOk();
});

it('checks the audience against the MCP resource on the MCP route', function () {
    $user = testUser();

    identityPost(issueTestToken([], $user, 'https://shop.test/ucp/mcp'), '/ucp/mcp/identity-test')
        ->assertOk()
        ->assertJsonPath('identity.resource', 'barker-mcp');

    identityPost(issueTestToken([], $user), '/ucp/mcp/identity-test')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="https://shop.test", error="invalid_token", resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp/mcp"');
});

it('refuses a token it cannot accept with 401 identity_required and an invalid_token challenge', function (Closure $token) {
    $response = identityPost($token())
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', IDENTITY_REST_CHALLENGE)
        ->assertJsonPath('messages.0.type', 'error')
        ->assertJsonPath('messages.0.code', 'identity_required')
        ->assertJsonPath('messages.0.severity', 'requires_buyer_review')
        ->assertJsonPath('messages.0.content', __('barker::identity.invalid_token'));

    expect($response)->toMatchUcpSchema('common/types/error_response.json');
})->with([
    'garbage' => [fn () => 'not-a-jwt'],
    'expired' => [fn () => issueTestToken([], testUser(), claims: ['expires' => '-10 minutes'])],
    'wrong audience' => [fn () => issueTestToken([], testUser(), 'https://elsewhere.test/api')],
    'untrusted issuer' => [fn () => issueTestToken([], testUser(), claims: ['iss' => 'https://rogue.test'])],
    'unknown user' => [fn () => issueTestToken([], (new User)->forceFill(['id' => 999]))],
]);

it('refuses a revoked token', function () {
    app()->instance(RevokedAccessTokens::class, new class implements RevokedAccessTokens
    {
        public function isRevoked(string $tokenId): bool
        {
            return $tokenId === 'jti-revoked';
        }
    });

    identityPost(issueTestToken([], testUser(), claims: ['jti' => 'jti-revoked']))
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', IDENTITY_REST_CHALLENGE);
});

it('accepts another audience while audience enforcement is off', function () {
    config(['barker.identity.audience.enforce' => false]);

    identityPost(issueTestToken([], testUser(), 'https://elsewhere.test/api'))->assertOk();
});
