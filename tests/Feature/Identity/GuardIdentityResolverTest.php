<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RefactorCircus\Barker\Domains\Identity\Contracts\IdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\ResolveIdentity;
use RefactorCircus\Barker\Domains\Identity\Support\GuardIdentityResolver;
use Workbench\App\Models\User;

/**
 * A user whose current token grants the given scopes, as Passport's
 * HasApiTokens would answer.
 *
 * @param  list<string>  $scopes
 */
function scopedUser(array $scopes): User
{
    $user = new class extends User
    {
        /** @var list<string> */
        public array $grantedScopes = [];

        public function tokenCan(string $scope): bool
        {
            return in_array($scope, $this->grantedScopes, true);
        }

        public function token(): object
        {
            return (object) ['oauth_client_id' => 'guard-client'];
        }
    };
    $user->forceFill(['id' => 7]);
    $user->grantedScopes = $scopes;

    return $user;
}

beforeEach(function () {
    config([
        'barker.guardian.enabled' => false,
        'barker.identity.guards' => ['barker-test'],
        'auth.guards.barker-test' => ['driver' => 'barker-test'],
    ]);
    app()->forgetScopedInstances();

    Auth::viaRequest('barker-test', fn (Request $request): ?User => $request->bearerToken() === 'good-token'
        ? scopedUser([UcpScope::CatalogLookup->value])
        : null);

    protocolRoute('/ucp/guard-test', function (Request $request): array {
        $identity = ResolveIdentity::identity($request);

        return ['user' => $identity?->user?->getAuthIdentifier(), 'scopes' => $identity?->scopes, 'client_id' => $identity?->clientId];
    }, ['barker.http', 'barker.identity']);
});

it('resolves through the configured guards while Guardian is off', function () {
    expect(app(IdentityResolver::class))->toBeInstanceOf(GuardIdentityResolver::class);
});

it('takes the user from the guard and the scopes from tokenCan', function () {
    protocolPost('/ucp/guard-test', [], ['Authorization' => 'Bearer good-token'])
        ->assertOk()
        ->assertExactJson(['user' => 7, 'scopes' => [UcpScope::CatalogLookup->value], 'client_id' => 'guard-client']);
});

it('refuses a token no guard accepts', function () {
    protocolPost('/ucp/guard-test', [], ['Authorization' => 'Bearer bad-token'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="https://shop.test", error="invalid_token", resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp"')
        ->assertJsonPath('messages.0.code', 'identity_required');
});
