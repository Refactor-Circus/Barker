<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Integrations\Guardian;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Identity\Contracts\IdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Support\BearerChallenge;
use RefactorCircus\Guardian\Domains\ResourceServer\Contracts\AccessTokenVerifier;
use RefactorCircus\Guardian\Domains\ResourceServer\Exceptions\InvalidAccessTokenException;
use RefactorCircus\Guardian\Domains\ResourceServer\Services\ProtectedResources;
use RefactorCircus\Guardian\Domains\ResourceServer\Support\AccessTokenClaims;
use RefactorCircus\Guardian\Domains\ResourceServer\Support\ProtectedResource;
use RefactorCircus\Guardian\Support\Issuer;

/**
 * The resolver while `guardian.enabled` is on (AC 31). Guardian's
 * `AccessTokenVerifier` checks the signature (or asks the authorization
 * server), expiry and revocation; this checks the rest the way Guardian's
 * `guardian.resource` middleware does, without requiring a token:
 *
 * - the issuer is one the resource trusts (its authorization servers, or
 *   Guardian's defaults) or Guardian's own;
 * - with `identity.audience.enforce` on, the audience names the resource
 *   (`barker-rest` or `barker-mcp`, by route);
 * - `sub` becomes the user through `identity.user_provider` (default: the
 *   `api` guard's provider). A token whose `sub` is absent or its own
 *   client id is a client-credentials token: an identity with no user. A
 *   `sub` naming no user is refused.
 */
final class GuardianIdentityResolver implements IdentityResolver
{
    public function __construct(
        private readonly AccessTokenVerifier $verifier,
        private readonly ProtectedResources $resources,
        private readonly AuthManager $auth,
        private readonly Repository $config,
        private readonly BearerChallenge $challenge,
    ) {}

    public function resolve(Request $request, string $bearer): Identity
    {
        $key = $this->challenge->resourceKeyFor($request);
        $resource = $this->resources->find($key);

        if ($resource === null) {
            throw $this->challenge->invalidToken($key);
        }

        try {
            $claims = $this->verifier->verify($bearer);
            $this->check($resource, $claims);
        } catch (InvalidAccessTokenException) {
            throw $this->challenge->invalidToken($key);
        }

        $user = null;

        if ($claims->subject !== null && $claims->subject !== $claims->clientId) {
            $user = $this->user($claims->subject) ?? throw $this->challenge->invalidToken($key);
        }

        return new Identity(
            user: $user,
            scopes: $claims->scopes,
            audience: $claims->audience,
            clientId: $claims->clientId,
            issuer: $claims->issuer,
            resourceKey: $key,
        );
    }

    /**
     * @throws InvalidAccessTokenException
     */
    private function check(ProtectedResource $resource, AccessTokenClaims $claims): void
    {
        $issuers = $resource->authorizationServers === [] ? $this->resources->defaultAuthorizationServers() : $resource->authorizationServers;
        $issuers = array_map(fn (string $issuer): string => rtrim($issuer, '/'), [...$issuers, Issuer::url()]);

        if ($claims->issuer === null || ! in_array(rtrim($claims->issuer, '/'), $issuers, true)) {
            throw InvalidAccessTokenException::because('The access token was issued by an authorization server this resource does not trust.');
        }

        if ($this->enforcesAudience() && ! $claims->isFor($resource->identifier())) {
            throw InvalidAccessTokenException::because('The access token was not issued for this resource.');
        }
    }

    private function enforcesAudience(): bool
    {
        $enforce = $this->config->get('barker.identity.audience.enforce', true);

        return is_bool($enforce) ? $enforce : filter_var($enforce, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    private function user(string $subject): ?Authenticatable
    {
        $provider = $this->config->get('barker.identity.user_provider');

        if (! is_string($provider) || $provider === '') {
            $provider = $this->config->get('auth.guards.api.provider');
        }

        $users = is_string($provider) && $provider !== '' ? $this->auth->createUserProvider($provider) : null;

        return $users?->retrieveById($subject);
    }
}
