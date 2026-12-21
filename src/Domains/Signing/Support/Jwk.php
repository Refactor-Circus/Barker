<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

use OpenSSLAsymmetricKey;
use RefactorCircus\Barker\Support\Base64Url;

/**
 * JSON Web Keys (RFC 7517) as Barker publishes and reads them: EC P-256
 * (`ES256`) and OKP Ed25519 (`EdDSA`, with ext-sodium), RFC 7638
 * thumbprints, and the verification key a platform JWK stands for.
 */
final class Jwk
{
    public const string ES256 = 'ES256';

    public const string EDDSA = 'EdDSA';

    /**
     * SubjectPublicKeyInfo up to the EC point: id-ecPublicKey, prime256v1,
     * and the BIT STRING header for a 65-byte uncompressed point.
     */
    private const string EC_P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * The members RFC 7638 §3.2 hashes, per key type.
     *
     * @var array<string, list<string>>
     */
    private const array THUMBPRINT_MEMBERS = [
        'EC' => ['crv', 'kty', 'x', 'y'],
        'OKP' => ['crv', 'kty', 'x'],
        'RSA' => ['e', 'kty', 'n'],
    ];

    /**
     * The public members of an EC P-256 key from its raw coordinates.
     *
     * @return array{kty: 'EC', crv: 'P-256', x: string, y: string}
     */
    public static function ec(string $x, string $y): array
    {
        return [
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => Base64Url::encode(str_pad($x, 32, "\0", STR_PAD_LEFT)),
            'y' => Base64Url::encode(str_pad($y, 32, "\0", STR_PAD_LEFT)),
        ];
    }

    /**
     * The public members of an Ed25519 key from its 32-byte public key.
     *
     * @return array{kty: 'OKP', crv: 'Ed25519', x: string}
     */
    public static function ed25519(string $publicKey): array
    {
        return ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => Base64Url::encode($publicKey)];
    }

    /**
     * The RFC 7638 SHA-256 thumbprint, base64url: the hash of the key
     * type's required members, sorted, as compact JSON. Null when the key
     * type is unknown or a required member is missing.
     *
     * @param  array<array-key, mixed>  $jwk
     */
    public static function thumbprint(array $jwk): ?string
    {
        $members = self::THUMBPRINT_MEMBERS[is_string($jwk['kty'] ?? null) ? $jwk['kty'] : ''] ?? null;

        if ($members === null) {
            return null;
        }

        $required = [];

        foreach ($members as $member) {
            if (! is_string($jwk[$member] ?? null)) {
                return null;
            }

            $required[$member] = $jwk[$member];
        }

        return Base64Url::encode(hash('sha256', (string) json_encode($required, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true));
    }

    /**
     * The algorithm a platform JWK verifies with: `ES256` for EC P-256,
     * `EdDSA` for Ed25519 while ext-sodium is loaded. Null for anything
     * else, including a JWK whose own `alg` names another algorithm.
     * `alg` is never taken from `Signature-Input`.
     *
     * @param  array<array-key, mixed>  $jwk
     */
    public static function algorithm(array $jwk): ?string
    {
        $algorithm = match ([$jwk['kty'] ?? null, $jwk['crv'] ?? null]) {
            ['EC', 'P-256'] => self::ES256,
            ['OKP', 'Ed25519'] => extension_loaded('sodium') ? self::EDDSA : null,
            default => null,
        };

        $declared = $jwk['alg'] ?? null;

        if ($algorithm === null || $declared === null) {
            return $algorithm;
        }

        return $declared === $algorithm || ($algorithm === self::EDDSA && $declared === 'Ed25519') ? $algorithm : null;
    }

    /**
     * Whether the JWK may verify signatures: its `use`, when present, is
     * `sig`, and its `key_ops`, when present, include `verify`.
     *
     * @param  array<array-key, mixed>  $jwk
     */
    public static function canVerify(array $jwk): bool
    {
        if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
            return false;
        }

        return ! isset($jwk['key_ops']) || (is_array($jwk['key_ops']) && in_array('verify', $jwk['key_ops'], true));
    }

    /**
     * The key a platform JWK verifies with: an OpenSSL public key (built
     * from an ASN.1 SubjectPublicKeyInfo) for EC P-256, the raw 32-byte
     * public key for Ed25519. Null when the JWK is of another type or its
     * members are malformed.
     *
     * @param  array<array-key, mixed>  $jwk
     * @return OpenSSLAsymmetricKey|non-empty-string|null
     */
    public static function verificationKey(array $jwk): OpenSSLAsymmetricKey|string|null
    {
        $x = is_string($jwk['x'] ?? null) ? Base64Url::decode($jwk['x']) : null;

        if (($jwk['kty'] ?? null) === 'OKP' && ($jwk['crv'] ?? null) === 'Ed25519') {
            return $x !== null && strlen($x) === 32 ? $x : null;
        }

        if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256') {
            return null;
        }

        $y = is_string($jwk['y'] ?? null) ? Base64Url::decode($jwk['y']) : null;

        if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
            return null;
        }

        $key = openssl_pkey_get_public(self::ecPublicPem($x, $y));

        return $key === false ? null : $key;
    }

    /**
     * The PEM SubjectPublicKeyInfo of an EC P-256 point.
     */
    public static function ecPublicPem(string $x, string $y): string
    {
        $der = (string) hex2bin(self::EC_P256_SPKI_PREFIX)."\x04".$x.$y;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }
}
