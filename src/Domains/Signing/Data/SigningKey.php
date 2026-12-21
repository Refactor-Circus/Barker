<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Data;

use Carbon\CarbonImmutable;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyStatus;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyType;
use RefactorCircus\Barker\Domains\Signing\Support\Der;
use RefactorCircus\Barker\Domains\Signing\Support\EcdsaSignature;
use RefactorCircus\Barker\Domains\Signing\Support\Jwk;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;
use SensitiveParameter;

/**
 * One of the business's signing keys: its `kid` (the RFC 7638 thumbprint),
 * type, rotation status and age, and the private material it signs with.
 *
 * The private material never leaves the object: `toArray()`, `publicJwk()`
 * and `__debugInfo()` carry the public half only, and serialising it throws.
 */
final readonly class SigningKey
{
    /**
     * The OID of Ed25519 (1.3.101.112), DER-encoded.
     */
    private const string ED25519_OID = "\x2b\x65\x70";

    /**
     * A PKCS#8 PrivateKeyInfo for Ed25519 up to the 32-byte seed.
     */
    private const string ED25519_PKCS8_PREFIX = '302e020100300506032b657004220420';

    /**
     * @param  array{kty: string, crv: string, x: string, y?: string}  $publicMembers
     * @param  string  $secret  the PEM of an EC key, or the 64-byte sodium secret key of an Ed25519 key
     */
    private function __construct(
        public string $kid,
        public KeyType $type,
        public KeyStatus $status,
        public ?CarbonImmutable $createdAt,
        private array $publicMembers,
        #[SensitiveParameter] private string $secret,
    ) {}

    /**
     * The key in a PEM: an EC P-256 private key (SEC 1 or PKCS#8), or an
     * Ed25519 PKCS#8 private key (needs ext-sodium).
     *
     * @throws InvalidSigningKeyException when the PEM is unreadable or of an unsupported type; the message never quotes it
     */
    public static function fromPem(
        #[SensitiveParameter] string $pem,
        KeyStatus $status = KeyStatus::Active,
        ?CarbonImmutable $createdAt = null,
    ): self {
        $seed = self::ed25519Seed($pem);

        if ($seed !== null) {
            if (! KeyType::Ed25519->isAvailable()) {
                throw new InvalidSigningKeyException('Ed25519 signing keys need ext-sodium.');
            }

            $pair = sodium_crypto_sign_seed_keypair($seed);
            $members = Jwk::ed25519(sodium_crypto_sign_publickey($pair));

            return new self(self::kidOf($members), KeyType::Ed25519, $status, $createdAt, $members, sodium_crypto_sign_secretkey($pair));
        }

        $key = openssl_pkey_get_private($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false) {
            throw new InvalidSigningKeyException('The signing key is not a readable, unencrypted private key PEM.');
        }

        $ec = $details['ec'] ?? null;

        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ! is_array($ec) || ($ec['curve_name'] ?? null) !== 'prime256v1' || ! is_string($ec['x'] ?? null) || ! is_string($ec['y'] ?? null)) {
            throw new InvalidSigningKeyException('The signing key type is unsupported; use an EC P-256 or Ed25519 key.');
        }

        $members = Jwk::ec($ec['x'], $ec['y']);

        return new self(self::kidOf($members), KeyType::Ec, $status, $createdAt, $members, $pem);
    }

    /**
     * A new private key PEM of the type: PKCS#8 for both.
     *
     * @throws InvalidSigningKeyException when this PHP cannot make one
     */
    public static function generatePem(KeyType $type = KeyType::Ec): string
    {
        if ($type === KeyType::Ed25519) {
            if (! $type->isAvailable()) {
                throw new InvalidSigningKeyException('Ed25519 signing keys need ext-sodium.');
            }

            $der = (string) hex2bin(self::ED25519_PKCS8_PREFIX).random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);

            return "-----BEGIN PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PRIVATE KEY-----\n";
        }

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($key === false || ! openssl_pkey_export($key, $pem) || ! is_string($pem)) {
            throw new InvalidSigningKeyException('OpenSSL could not make an EC P-256 key.');
        }

        return $pem;
    }

    /**
     * The public JWK the profile publishes:
     * `{kid, kty, crv, x, y?, use: "sig", alg}`.
     *
     * @return array{kid: string, kty: string, crv: string, x: string, y?: string, use: 'sig', alg: string}
     */
    public function publicJwk(): array
    {
        return ['kid' => $this->kid, ...$this->publicMembers, 'use' => 'sig', 'alg' => $this->type->algorithm()];
    }

    /**
     * The JWS algorithm the key signs with: `ES256` or `EdDSA`.
     */
    public function algorithm(): string
    {
        return $this->type->algorithm();
    }

    public function isActive(): bool
    {
        return $this->status === KeyStatus::Active;
    }

    /**
     * The raw signature over the bytes: fixed-width `r||s` for ES256, the
     * 64-byte signature for EdDSA.
     *
     * @throws InvalidSigningKeyException when the crypto library refuses
     */
    public function sign(string $data): string
    {
        if ($this->type === KeyType::Ed25519) {
            if ($this->secret === '') {
                throw new InvalidSigningKeyException('The Ed25519 key '.$this->kid.' has no secret.');
            }

            return sodium_crypto_sign_detached($data, $this->secret);
        }

        $key = openssl_pkey_get_private($this->secret);

        if ($key === false || ! openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256) || ! is_string($der)) {
            throw new InvalidSigningKeyException('OpenSSL could not sign with the key '.$this->kid.'.');
        }

        return EcdsaSignature::toRaw($der) ?? throw new InvalidSigningKeyException('OpenSSL returned a malformed ECDSA signature.');
    }

    /**
     * The key's public description; never the private material.
     *
     * @return array{kid: string, type: string, status: string, created_at: string|null, jwk: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'kid' => $this->kid,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'created_at' => $this->createdAt?->toIso8601String(),
            'jwk' => $this->publicJwk(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * Keys are never serialised: a cache or queue payload would carry the
     * private material.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new InvalidSigningKeyException('A signing key cannot be serialised.');
    }

    /**
     * @param  array<string, string>  $members
     */
    private static function kidOf(array $members): string
    {
        return Jwk::thumbprint($members) ?? throw new InvalidSigningKeyException('The signing key has no thumbprint.');
    }

    /**
     * The 32-byte seed of an Ed25519 PKCS#8 PEM (OID 1.3.101.112), or null
     * when the PEM holds another kind of key.
     *
     * @return non-empty-string|null
     */
    private static function ed25519Seed(#[SensitiveParameter] string $pem): ?string
    {
        if (preg_match('/-----BEGIN PRIVATE KEY-----(.+?)-----END PRIVATE KEY-----/s', $pem, $match) !== 1) {
            return null;
        }

        $der = base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);
        $children = $der === false ? null : Der::sequence($der);

        if ($children === null || count($children) < 3 || $children[1][0] !== Der::SEQUENCE || $children[2][0] !== Der::OCTET_STRING) {
            return null;
        }

        $algorithm = Der::sequence(Der::encode(Der::SEQUENCE, $children[1][1]));

        if ($algorithm === null || ($algorithm[0] ?? null) !== [Der::OBJECT_IDENTIFIER, self::ED25519_OID]) {
            return null;
        }

        $privateKey = $children[2][1];

        if (strlen($privateKey) !== 34 || ! str_starts_with($privateKey, "\x04\x20")) {
            return null;
        }

        $seed = substr($privateKey, 2);

        return $seed === '' ? null : $seed;
    }
}
