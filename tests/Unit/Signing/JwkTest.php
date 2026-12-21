<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Signing\Support\Jwk;
use RefactorCircus\Barker\Support\Base64Url;

it('reproduces the RFC 7638 §3.1 thumbprint', function (): void {
    $jwk = [
        'kty' => 'RSA',
        'n' => '0vx7agoebGcQSuuPiLJXZptN9nndrQmbXEps2aiAFbWhM78LhWx4cbbfAAtVT86zwu1RK7aPFFxuhDR1L6tSoc_BJECPebWKRXjBZCiFV4n3oknjhMstn64tZ_2W-5JsGY4Hc5n9yBXArwl93lqt7_RN5w6Cf0h4QyQ5v-65YGjQR0_FDW2QvzqY368QQMicAtaSqzs8KJZgnYb9c7d0zgdAZHzu6qMQvRL5hajrn1n91CbOpbISD08qNLyrdkt-bFTWhAI4vMQFh6WeZu0fM4lFd2NcRwr3XPksINHaQ-G_xBniIqbw0Ls1jF44-csFCur-kEgU8awapJzKnqDKgw',
        'e' => 'AQAB',
        'alg' => 'RS256',
        'kid' => '2011-04-29',
    ];

    expect(Jwk::thumbprint($jwk))->toBe('NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs');
});

it('hashes only the required EC members, in lexicographic order', function (): void {
    $jwk = [
        'kid' => 'ignored',
        'y' => 'Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0',
        'x' => 'qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA',
        'kty' => 'EC',
        'crv' => 'P-256',
        'use' => 'sig',
    ];
    $canonical = '{"crv":"P-256","kty":"EC","x":"qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA","y":"Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0"}';

    expect(Jwk::thumbprint($jwk))->toBe(Base64Url::encode(hash('sha256', $canonical, true)));
});

it('has no thumbprint for an unknown key type or a missing member', function (array $jwk): void {
    expect(Jwk::thumbprint($jwk))->toBeNull();
})->with([
    'unknown type' => [['kty' => 'oct', 'k' => 'abc']],
    'missing y' => [['kty' => 'EC', 'crv' => 'P-256', 'x' => 'abc']],
]);

it('turns an EC P-256 JWK into the SubjectPublicKeyInfo PEM of RFC 9421 B.1.3', function (): void {
    $key = Jwk::verificationKey([
        'kty' => 'EC',
        'crv' => 'P-256',
        'x' => 'qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA',
        'y' => 'Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0',
    ]);

    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class)
        ->and(openssl_pkey_get_details($key)['key'] ?? null)->toBe(
            "-----BEGIN PUBLIC KEY-----\n"
            ."MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEqIVYZVLCrPZHGHjP17CTW0/+D9Lf\n"
            ."w0EkjqF7xB4FivAxzic30tMM4GF+hR6Dxh71Z50VGGdldkkDXZCnTNnoXQ==\n"
            ."-----END PUBLIC KEY-----\n",
        );
});

it('turns an Ed25519 JWK into the raw public key', function (): void {
    expect(Jwk::verificationKey(['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'JrQLj5P_89iXES9-vFgrIy29clF9CC_oPPsw3c5D0bs']))
        ->toBe(base64_decode('JrQLj5P/89iXES9+vFgrIy29clF9CC/oPPsw3c5D0bs='));
});

it('has no verification key for other or malformed JWKs', function (array $jwk): void {
    expect(Jwk::verificationKey($jwk))->toBeNull();
})->with([
    'rsa' => [['kty' => 'RSA', 'n' => 'abc', 'e' => 'AQAB']],
    'p-384' => [['kty' => 'EC', 'crv' => 'P-384', 'x' => 'abc', 'y' => 'abc']],
    'short x' => [['kty' => 'EC', 'crv' => 'P-256', 'x' => 'abc', 'y' => 'abc']],
    'short okp' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'abc']],
]);

it('takes the algorithm from the key type, never from elsewhere', function (array $jwk, ?string $algorithm): void {
    expect(Jwk::algorithm($jwk))->toBe($algorithm);
})->with([
    'ec' => [['kty' => 'EC', 'crv' => 'P-256'], 'ES256'],
    'ec with matching alg' => [['kty' => 'EC', 'crv' => 'P-256', 'alg' => 'ES256'], 'ES256'],
    'ec with another alg' => [['kty' => 'EC', 'crv' => 'P-256', 'alg' => 'ES384'], null],
    'p-384' => [['kty' => 'EC', 'crv' => 'P-384'], null],
    'rsa' => [['kty' => 'RSA'], null],
]);

it('gives EdDSA for Ed25519 when sodium is loaded', function (): void {
    expect(Jwk::algorithm(['kty' => 'OKP', 'crv' => 'Ed25519']))->toBe('EdDSA')
        ->and(Jwk::algorithm(['kty' => 'OKP', 'crv' => 'Ed25519', 'alg' => 'Ed25519']))->toBe('EdDSA');
})->skip(! extension_loaded('sodium'), 'ext-sodium is not loaded');

it('only lets signature keys verify', function (array $jwk, bool $canVerify): void {
    expect(Jwk::canVerify($jwk))->toBe($canVerify);
})->with([
    'no use' => [['kty' => 'EC'], true],
    'sig' => [['use' => 'sig'], true],
    'enc' => [['use' => 'enc'], false],
    'verify op' => [['key_ops' => ['verify']], true],
    'encrypt op' => [['key_ops' => ['encrypt']], false],
]);
