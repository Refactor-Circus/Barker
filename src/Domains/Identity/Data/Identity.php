<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Data;

use Illuminate\Contracts\Auth\Authenticatable;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;

/**
 * Who a validated bearer token speaks for on one protocol request.
 *
 * A token with a user is a linked buyer's; one without (client
 * credentials) authenticates only the agent platform. `resourceKey` is the
 * protected resource the token was checked against: `barker-rest` or
 * `barker-mcp`.
 */
final readonly class Identity
{
    /**
     * @param  list<string>  $scopes
     * @param  list<string>  $audience
     */
    public function __construct(
        public ?Authenticatable $user,
        public array $scopes,
        public array $audience,
        public ?string $clientId,
        public ?string $issuer,
        public string $resourceKey,
    ) {}

    /**
     * Whether a buyer's account stands behind the token.
     */
    public function hasUser(): bool
    {
        return $this->user !== null;
    }

    /**
     * Whether the token grants the scope (`*` grants every scope).
     */
    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true) || in_array('*', $this->scopes, true);
    }

    /**
     * Whether the token grants any scope Barker serves.
     */
    public function hasAnyUcpScope(): bool
    {
        foreach (UcpScope::values() as $scope) {
            if ($this->hasScope($scope)) {
                return true;
            }
        }

        return false;
    }
}
