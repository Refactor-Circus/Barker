<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyStatus;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyType;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageVerifier;
use RefactorCircus\Barker\Domains\Signing\Support\Jwk;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;

it('reads the RFC 9421 B.1.3 EC key and publishes its public JWK', function (): void {
    $key = SigningKey::fromPem(
        "-----BEGIN EC PRIVATE KEY-----\n"
        ."MHcCAQEEIFKbhfNZfpDsW43+0+JjUr9K+bTeuxopu653+hBaXGA7oAoGCCqGSM49\n"
        ."AwEHoUQDQgAEqIVYZVLCrPZHGHjP17CTW0/+D9Lfw0EkjqF7xB4FivAxzic30tMM\n"
        ."4GF+hR6Dxh71Z50VGGdldkkDXZCnTNnoXQ==\n"
        ."-----END EC PRIVATE KEY-----\n",
    );
    $members = ['kty' => 'EC', 'crv' => 'P-256', 'x' => 'qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA', 'y' => 'Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0'];

    expect($key->type)->toBe(KeyType::Ec)
        ->and($key->kid)->toBe(Jwk::thumbprint($members))
        ->and($key->publicJwk())->toBe(['kid' => $key->kid, ...$members, 'use' => 'sig', 'alg' => 'ES256']);
});

it('reads the RFC 9421 B.1.4 Ed25519 PKCS#8 key', function (): void {
    $key = SigningKey::fromPem("-----BEGIN PRIVATE KEY-----\nMC4CAQAwBQYDK2VwBCIEIJ+DYvh6SEqVTm50DFtMDoQikTmiCqirVv9mWG9qfSnF\n-----END PRIVATE KEY-----\n");

    expect($key->type)->toBe(KeyType::Ed25519)
        ->and($key->publicJwk())->toBe([
            'kid' => $key->kid,
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => 'JrQLj5P_89iXES9-vFgrIy29clF9CC_oPPsw3c5D0bs',
            'use' => 'sig',
            'alg' => 'EdDSA',
        ]);
})->skip(! extension_loaded('sodium'), 'ext-sodium is not loaded');

it('signs what its own public JWK verifies', function (string $type): void {
    $key = SigningKey::fromPem(testSigningKeyPem($type));
    $signature = $key->sign('base');

    expect(strlen($signature))->toBe(64)
        ->and((new HttpMessageVerifier)->verifySignature('base', $signature, $key->publicJwk()))->toBeTrue();
})->with(['ec', 'ed25519']);

it('never exposes the private material', function (string $type): void {
    $pem = testSigningKeyPem($type);
    $key = SigningKey::fromPem($pem, KeyStatus::Retiring, CarbonImmutable::parse('2026-01-01'));
    $dump = print_r($key, true).var_export($key->toArray(), true).json_encode($key->publicJwk());

    expect($dump)->not->toContain('PRIVATE KEY')
        ->not->toContain(trim(explode("\n", $pem)[1]))
        ->and($key->publicJwk())->not->toHaveKey('d')
        ->and($key->toArray())->toMatchArray(['type' => $type, 'status' => 'retiring', 'created_at' => '2026-01-01T00:00:00+00:00'])
        ->and(fn () => serialize($key))->toThrow(InvalidSigningKeyException::class);
})->with(['ec', 'ed25519']);

it('refuses unreadable and unsupported keys without quoting them', function (string $pem): void {
    expect(fn () => SigningKey::fromPem($pem))->toThrow(function (InvalidSigningKeyException $exception) use ($pem): void {
        expect($exception->getMessage())->not->toContain($pem);
    });
})->with([
    'garbage' => ['not a key'],
    'rsa' => [(function (): string {
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $pem);

        return $pem;
    })()],
    'p-384' => [(function (): string {
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']), $pem);

        return $pem;
    })()],
]);

it('generates PKCS#8 keys of either type', function (string $type): void {
    $pem = SigningKey::generatePem(KeyType::from($type));

    expect($pem)->toStartWith('-----BEGIN PRIVATE KEY-----')
        ->and(SigningKey::fromPem($pem)->type->value)->toBe($type);
})->with(['ec', 'ed25519']);
