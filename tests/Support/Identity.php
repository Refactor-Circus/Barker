<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Http;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Guardian\Domains\ResourceServer\Support\Jwk;
use Workbench\App\Models\User;
use Workbench\Database\Factories\UserFactory;

/*
|--------------------------------------------------------------------------
| Identity helpers
|--------------------------------------------------------------------------
|
| Real access tokens for Barker's identity layer, as another authorization
| server would issue them: RFC 9068 JWTs from `https://as.test`, signed
| with an RSA key whose JWKS is faked at `https://as.test/jwks`. Guardian's
| verifier is pointed at that JWKS and trusts that issuer, so the tokens go
| through the same checks (signature, expiry, revocation, issuer,
| audience) as in production.
|
|     $token = issueTestToken([UcpScope::CatalogSearch->value], testUser());
|     protocolPost('/ucp/catalog/search', $body, ['Authorization' => 'Bearer '.$token]);
|
*/

const IDENTITY_TEST_ISSUER = 'https://as.test';

/**
 * The RSA key pair standing in for the authorization server's, made once
 * per process.
 *
 * @return array{private: string, public: string}
 */
function identityTestKeys(): array
{
    static $keys = null;

    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false || ! openssl_pkey_export($key, $private) || ! is_string($private)) {
            throw new RuntimeException('Could not make the test authorization server key.');
        }

        $details = openssl_pkey_get_details($key);
        $keys = ['private' => $private, 'public' => is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : ''];
    }

    return $keys;
}

/**
 * Point Guardian's verifier at the test issuer and fake its JWKS. Safe to
 * call more than once per test.
 */
function fakeIdentityIssuer(): void
{
    if (config('guardian.resource_server.jwt.jwks_uri') === IDENTITY_TEST_ISSUER.'/jwks') {
        return;
    }

    config([
        'guardian.resource_server.jwt.jwks_uri' => IDENTITY_TEST_ISSUER.'/jwks',
        'guardian.resource_server.authorization_servers' => [IDENTITY_TEST_ISSUER],
    ]);

    Http::fake([IDENTITY_TEST_ISSUER.'/jwks' => Http::response(['keys' => [Jwk::fromPem(identityTestKeys()['public'])]])]);
}

/**
 * A signed access token from the test issuer.
 *
 * - `$user` null makes a client-credentials token (`sub` = the client id):
 *   it authenticates the agent platform only.
 * - `$audience` defaults to the REST endpoint (`barker-rest`'s identifier).
 * - `$claims` overrides or adds claims: `iss`, `jti`, `expires` (a relative
 *   time such as '-10 minutes').
 *
 * @param  list<string>  $scopes
 * @param  array<string, string>  $claims
 */
function issueTestToken(array $scopes, ?Authenticatable $user = null, ?string $audience = null, ?string $clientId = 'platform-client', array $claims = []): string
{
    fakeIdentityIssuer();

    $keys = identityTestKeys();
    $config = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($keys['private']), InMemory::plainText($keys['public']));
    $now = new DateTimeImmutable;
    $subject = $user === null ? $clientId : (string) $user->getAuthIdentifier();

    $builder = $config->builder(ChainedFormatter::withUnixTimestampDates())
        ->withHeader('typ', 'at+jwt')
        ->withHeader('kid', (string) (Jwk::fromPem($keys['public'])['kid'] ?? ''))
        ->issuedBy($claims['iss'] ?? IDENTITY_TEST_ISSUER)
        ->permittedFor($audience ?? app(Barker::class)->protectedResources()[Barker::REST_RESOURCE]['resource'])
        ->identifiedBy($claims['jti'] ?? 'jti-'.bin2hex(random_bytes(6)))
        ->issuedAt($now)
        ->expiresAt($now->modify($claims['expires'] ?? '+1 hour'))
        ->withClaim('scope', implode(' ', $scopes));

    if ($subject !== null && $subject !== '') {
        $builder = $builder->relatedTo($subject);
    }

    if ($clientId !== null) {
        $builder = $builder->withClaim('client_id', $clientId);
    }

    return $builder->getToken($config->signer(), $config->signingKey())->toString();
}

/**
 * A saved user of the workbench app (the `api` guard's provider).
 *
 * Guardian records a password history row for a new user, and its
 * migrations refuse to roll back tables holding rows; the test database
 * is throwaway, so the rollback is forced.
 */
function testUser(): User
{
    config(['guardian.migrations.force_rollback' => true]);

    return UserFactory::new()->createOne();
}
