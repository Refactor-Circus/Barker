<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Identity\Contracts\IdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;

/**
 * The resolver while `guardian.enabled` is off: the first of
 * `identity.guards` (default `['api']`, e.g. Passport) that authenticates
 * the request gives the user, and its token's `tokenCan()` gives the UCP
 * scopes. A token no guard accepts is refused. These guards check no
 * audience or issuer; Guardian's resolver does.
 */
final class GuardIdentityResolver implements IdentityResolver
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly Repository $config,
        private readonly BearerChallenge $challenge,
    ) {}

    public function resolve(Request $request, string $bearer): Identity
    {
        foreach ($this->guards() as $name) {
            $guard = $this->auth->guard($name);

            if (method_exists($guard, 'setRequest')) {
                $guard->setRequest($request);
            }

            $user = $guard->user();

            if ($user instanceof Authenticatable) {
                return new Identity(
                    user: $user,
                    scopes: $this->scopes($user),
                    audience: [],
                    clientId: $this->clientId($user),
                    issuer: null,
                    resourceKey: $this->challenge->resourceKeyFor($request),
                );
            }
        }

        throw $this->challenge->invalidToken($this->challenge->resourceKeyFor($request));
    }

    /**
     * @return list<string>
     */
    private function guards(): array
    {
        $guards = $this->config->get('barker.identity.guards', ['api']);

        return array_values(array_filter(is_array($guards) ? $guards : [$guards], fn (mixed $guard): bool => is_string($guard) && $guard !== ''));
    }

    /**
     * The UCP scopes the user's current token grants.
     *
     * @return list<string>
     */
    private function scopes(Authenticatable $user): array
    {
        if (! method_exists($user, 'tokenCan')) {
            return [];
        }

        return array_values(array_filter(UcpScope::values(), fn (string $scope): bool => $user->tokenCan($scope) === true));
    }

    private function clientId(Authenticatable $user): ?string
    {
        $token = method_exists($user, 'token') ? $user->token() : null;
        $clientId = is_object($token) ? data_get($token, 'oauth_client_id', data_get($token, 'client_id')) : null;

        return is_string($clientId) && $clientId !== '' ? $clientId : (is_int($clientId) ? (string) $clientId : null);
    }
}
