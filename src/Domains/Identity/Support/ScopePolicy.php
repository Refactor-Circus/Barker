<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use WeakMap;

/**
 * What a token earns on one operation, per its scope (a `UcpScope` value):
 *
 * - `gate()` enforces `identity_linking.scopes`: an operation whose scope
 *   is listed there needs a buyer's token holding it. Call it once per
 *   operation, before the action runs, on both transports:
 *
 *       $policy->gate(ResolveIdentity::identity($request), UcpScope::CatalogSearch->value, ResolveIdentity::tokenPresented($request));
 *
 * - `isLinkedBuyer()` / `buyer()` decide personalisation per
 *   `identity.personalization.scopes` (`any_ucp`, `operation`, `none`) and
 *   the `BuyerResolver`: a request gets account prices only when `buyer()`
 *   returns one.
 *
 * `gatedScopes()` is the same list the profile advertises as the
 * identity-linking capability's `config.scopes`.
 *
 * Bound scoped: the `BuyerResolver` answer for a user is kept for the
 * request, so the controller and the catalog pipeline resolve it once.
 */
final class ScopePolicy
{
    public const string ANY_UCP = 'any_ucp';

    public const string OPERATION = 'operation';

    public const string NONE = 'none';

    /**
     * The `BuyerResolver` answer per user, for this request.
     *
     * @var WeakMap<Authenticatable, Buyer|null>
     */
    private WeakMap $buyersByUser;

    public function __construct(
        private readonly Repository $config,
        private readonly BearerChallenge $challenge,
        private readonly BuyerResolver $buyers,
        private readonly Container $container,
    ) {
        $this->buyersByUser = new WeakMap;
    }

    /**
     * The scopes that gate their operations (`identity_linking.scopes`).
     *
     * @return list<string>
     */
    public function gatedScopes(): array
    {
        $scopes = $this->config->get('barker.identity_linking.scopes', []);

        return is_array($scopes) ? array_values(array_filter(array_keys($scopes), is_string(...))) : [];
    }

    /**
     * Whether an operation with this scope needs a buyer's token.
     */
    public function gates(string $operationScope): bool
    {
        return in_array($operationScope, $this->gatedScopes(), true);
    }

    /**
     * Refuse the operation unless the identity may run it.
     *
     * - not gated: passes, token or not;
     * - no token, or a token without a user: 401 `identity_required`
     *   (`error="invalid_token"` in the challenge only when a token was
     *   sent);
     * - a buyer's token without the scope: 403 `insufficient_scope`, with
     *   `scope` naming the full set the operation needs.
     *
     * Both carry severity `requires_buyer_review`. `$resourceKey` names the
     * protected resource of the challenge (`barker-rest`, `barker-mcp`);
     * by default the identity's, else the current request's.
     *
     * @throws ProtocolErrorException
     */
    public function gate(?Identity $identity, string $operationScope, bool $tokenPresented, ?string $resourceKey = null): void
    {
        if (! $this->gates($operationScope)) {
            return;
        }

        $resourceKey ??= $identity->resourceKey ?? $this->currentResourceKey();

        if ($identity === null || ! $identity->hasUser()) {
            throw $this->challenge->identityRequired($resourceKey, $tokenPresented || $identity !== null);
        }

        if (! $identity->hasScope($operationScope)) {
            throw $this->challenge->insufficientScope($resourceKey, [$operationScope]);
        }
    }

    /**
     * Whether the identity is a linked buyer's for this operation under
     * `identity.personalization.scopes`: a valid token with a user, and
     * any UCP scope (`any_ucp`, default), the operation's own scope
     * (`operation`) or no scope at all (`none`).
     *
     * @throws InvalidConfigurationException on an unknown policy
     */
    public function isLinkedBuyer(?Identity $identity, string $operationScope): bool
    {
        if ($identity === null || ! $identity->hasUser()) {
            return false;
        }

        return match ($this->personalizationPolicy()) {
            self::ANY_UCP => $identity->hasAnyUcpScope(),
            self::OPERATION => $identity->hasScope($operationScope),
            self::NONE => true,
        };
    }

    /**
     * The buyer account to personalise this operation for, or null for
     * public prices: a linked buyer (`isLinkedBuyer()`) whose user the
     * `BuyerResolver` maps to an account.
     *
     * @throws InvalidConfigurationException on an unknown policy
     */
    public function buyer(?Identity $identity, string $operationScope): ?Buyer
    {
        if (! $this->isLinkedBuyer($identity, $operationScope) || $identity?->user === null) {
            return null;
        }

        $user = $identity->user;

        if (! $this->buyersByUser->offsetExists($user)) {
            $this->buyersByUser[$user] = $this->buyers->resolve($user);
        }

        return $this->buyersByUser[$user];
    }

    /**
     * @return self::ANY_UCP|self::OPERATION|self::NONE
     *
     * @throws InvalidConfigurationException
     */
    private function personalizationPolicy(): string
    {
        $policy = $this->config->get('barker.identity.personalization.scopes', self::ANY_UCP);

        return match ($policy) {
            null, '', self::ANY_UCP => self::ANY_UCP,
            self::OPERATION => self::OPERATION,
            self::NONE => self::NONE,
            default => throw InvalidConfigurationException::forKey(
                'barker.identity.personalization.scopes',
                sprintf('use %s, %s or %s.', self::ANY_UCP, self::OPERATION, self::NONE),
            ),
        };
    }

    private function currentResourceKey(): string
    {
        if (! $this->container->bound('request')) {
            return Barker::REST_RESOURCE;
        }

        return $this->challenge->resourceKeyFor($this->container->make(Request::class));
    }
}
