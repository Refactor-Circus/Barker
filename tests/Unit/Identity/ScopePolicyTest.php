<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Identity\Support\NullBuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Support\ScopePolicy;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Workbench\App\Models\User;

const IDENTITY_SEARCH_SCOPE = 'dev.ucp.shopping.catalog.search:read';

const IDENTITY_LOOKUP_SCOPE = 'dev.ucp.shopping.catalog.lookup:read';

/**
 * @param  list<string>  $scopes
 */
function policyIdentity(array $scopes, bool $withUser = true, string $resourceKey = 'barker-rest'): Identity
{
    return new Identity($withUser ? new User(['name' => 'Buyer']) : null, $scopes, ['https://shop.test/ucp'], 'platform-client', 'https://as.test', $resourceKey);
}

function scopePolicy(): ScopePolicy
{
    return app(ScopePolicy::class);
}

/**
 * The protocol error gate() throws, if any.
 */
function gateError(?Identity $identity, string $scope, bool $tokenPresented): ?ProtocolErrorException
{
    try {
        scopePolicy()->gate($identity, $scope, $tokenPresented);
    } catch (ProtocolErrorException $exception) {
        return $exception;
    }

    return null;
}

describe('isLinkedBuyer', function () {
    it('follows identity.personalization.scopes', function (string $policy, ?array $scopes, bool $withUser, bool $linked) {
        config(['barker.identity.personalization.scopes' => $policy]);
        $identity = $scopes === null ? null : policyIdentity($scopes, $withUser);

        expect(scopePolicy()->isLinkedBuyer($identity, IDENTITY_SEARCH_SCOPE))->toBe($linked);
    })->with([
        'any_ucp: no token' => ['any_ucp', null, true, false],
        'any_ucp: operation scope' => ['any_ucp', [IDENTITY_SEARCH_SCOPE], true, true],
        'any_ucp: another UCP scope' => ['any_ucp', [IDENTITY_LOOKUP_SCOPE], true, true],
        'any_ucp: wildcard' => ['any_ucp', ['*'], true, true],
        'any_ucp: no UCP scope' => ['any_ucp', ['profile'], true, false],
        'any_ucp: client token' => ['any_ucp', [IDENTITY_SEARCH_SCOPE], false, false],
        'operation: operation scope' => ['operation', [IDENTITY_SEARCH_SCOPE], true, true],
        'operation: another UCP scope' => ['operation', [IDENTITY_LOOKUP_SCOPE], true, false],
        'operation: no scope' => ['operation', [], true, false],
        'operation: client token' => ['operation', [IDENTITY_SEARCH_SCOPE], false, false],
        'none: no scope' => ['none', [], true, true],
        'none: no token' => ['none', null, true, false],
        'none: client token' => ['none', [], false, false],
    ]);

    it('refuses an unknown policy, naming the key', function () {
        config(['barker.identity.personalization.scopes' => 'everyone']);

        scopePolicy()->isLinkedBuyer(policyIdentity([IDENTITY_SEARCH_SCOPE]), IDENTITY_SEARCH_SCOPE);
    })->throws(InvalidConfigurationException::class, 'barker.identity.personalization.scopes');
});

describe('buyer', function () {
    it('is null with the default NullBuyerResolver', function () {
        expect(app(BuyerResolver::class))->toBeInstanceOf(NullBuyerResolver::class)
            ->and(scopePolicy()->buyer(policyIdentity([IDENTITY_SEARCH_SCOPE]), IDENTITY_SEARCH_SCOPE))->toBeNull();
    });

    it('asks the BuyerResolver only for a linked buyer', function (?array $scopes, bool $hasAccount, bool $expectBuyer) {
        app()->forgetScopedInstances();
        app()->instance(BuyerResolver::class, new class($hasAccount) implements BuyerResolver
        {
            public function __construct(private readonly bool $hasAccount) {}

            public function resolve(Authenticatable $user): ?Buyer
            {
                return $this->hasAccount ? new Buyer('ACME-1', $user) : null;
            }
        });

        $buyer = scopePolicy()->buyer($scopes === null ? null : policyIdentity($scopes), IDENTITY_SEARCH_SCOPE);

        expect($buyer?->accountId)->toBe($expectBuyer ? 'ACME-1' : null);
    })->with([
        'token absent' => [null, true, false],
        'scope present, account present' => [[IDENTITY_SEARCH_SCOPE], true, true],
        'scope present, account absent' => [[IDENTITY_SEARCH_SCOPE], false, false],
        'scope absent, account present' => [['profile'], true, false],
    ]);
});

describe('gate', function () {
    it('lets anything through for an operation whose scope is not gated', function (?Identity $identity) {
        expect(gateError($identity, IDENTITY_SEARCH_SCOPE, $identity !== null))->toBeNull();
    })->with([
        'no token' => [null],
        'client token' => [fn () => policyIdentity([], withUser: false)],
    ]);

    it('gates the operations of the scopes in identity_linking.scopes', function (?array $scopes, bool $withUser, bool $tokenPresented, ?string $code, ?int $status, ?string $challenge) {
        config(['barker.identity_linking.scopes' => [IDENTITY_SEARCH_SCOPE => []]]);
        $identity = $scopes === null ? null : policyIdentity($scopes, $withUser);

        $error = gateError($identity, IDENTITY_SEARCH_SCOPE, $tokenPresented);

        if ($code === null) {
            expect($error)->toBeNull();

            return;
        }

        expect($error)->not->toBeNull()
            ->and($error->ucpCode)->toBe($code)
            ->and($error->status)->toBe($status)
            ->and($error->severity)->toBe(ProtocolErrorException::REQUIRES_BUYER_REVIEW)
            ->and($error->rpcCode)->toBe(ProtocolErrorException::RPC_SERVER)
            ->and($error->headers['WWW-Authenticate'])->toBe($challenge);
    })->with([
        'no token' => [null, true, false, 'identity_required', 401,
            'Bearer realm="https://shop.test", resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp"'],
        'client token' => [[IDENTITY_SEARCH_SCOPE], false, true, 'identity_required', 401,
            'Bearer realm="https://shop.test", error="invalid_token", resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp"'],
        'buyer token without the scope' => [[IDENTITY_LOOKUP_SCOPE], true, true, 'insufficient_scope', 403,
            'Bearer realm="https://shop.test", error="insufficient_scope", scope="'.IDENTITY_SEARCH_SCOPE.'", resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp"'],
        'buyer token with the scope' => [[IDENTITY_SEARCH_SCOPE], true, true, null, null, null],
        'buyer token with every scope' => [['*'], true, true, null, null, null],
    ]);

    it('does not gate an operation whose own scope is not listed', function () {
        config(['barker.identity_linking.scopes' => [IDENTITY_LOOKUP_SCOPE => []]]);

        expect(gateError(null, IDENTITY_SEARCH_SCOPE, false))->toBeNull()
            ->and(gateError(null, IDENTITY_LOOKUP_SCOPE, false)?->ucpCode)->toBe('identity_required');
    });

    it('points the challenge at the identity\'s protected resource', function () {
        config(['barker.identity_linking.scopes' => [IDENTITY_SEARCH_SCOPE => []]]);

        expect(gateError(policyIdentity([], resourceKey: 'barker-mcp'), IDENTITY_SEARCH_SCOPE, true)?->headers['WWW-Authenticate'])
            ->toContain('resource_metadata="https://shop.test/.well-known/oauth-protected-resource/ucp/mcp"');
    });

    it('gates exactly the scopes the profile advertises', function () {
        config(['barker.identity_linking.scopes' => [IDENTITY_SEARCH_SCOPE => [], IDENTITY_LOOKUP_SCOPE => []]]);

        expect(scopePolicy()->gatedScopes())->toBe(array_keys(config('barker.identity_linking.scopes')))
            ->and(collect(UcpScope::values())->filter(fn (string $scope): bool => scopePolicy()->gates($scope))->values()->all())
            ->toBe(scopePolicy()->gatedScopes());

        config(['barker.identity_linking.scopes' => []]);

        expect(scopePolicy()->gatedScopes())->toBe([]);
    });
});
