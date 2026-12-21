<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Signing\Support\EcdsaSignature;

it('converts DER to fixed-width r||s and back', function (string $r, string $s): void {
    $raw = str_pad($r, 32, "\0", STR_PAD_LEFT).str_pad($s, 32, "\0", STR_PAD_LEFT);

    $der = EcdsaSignature::toDer($raw);

    expect($der)->not->toBeNull()
        ->and(EcdsaSignature::toRaw((string) $der))->toBe($raw);
})->with([
    'high bit set' => [str_repeat("\xff", 32), str_repeat("\x80", 32)],
    'leading zeros' => ["\x00\x00\x01".str_repeat("\x22", 29), "\x7f".str_repeat("\x11", 31)],
    'short integers' => ["\x01", "\x02"],
]);

it('writes minimal DER integers, padding the high bit', function (): void {
    $raw = str_repeat("\0", 31)."\x80".str_repeat("\0", 31)."\x01";

    expect(bin2hex((string) EcdsaSignature::toDer($raw)))->toBe('3007020200800201'.'01');
});

it('round-trips an OpenSSL signature that still verifies', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_sign('payload', $der, $key, OPENSSL_ALGO_SHA256);

    $raw = EcdsaSignature::toRaw($der);

    expect(strlen((string) $raw))->toBe(64)
        ->and(openssl_verify('payload', (string) EcdsaSignature::toDer((string) $raw), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256))->toBe(1);
});

it('rejects malformed input', function (): void {
    expect(EcdsaSignature::toRaw('not der'))->toBeNull()
        ->and(EcdsaSignature::toRaw(hex2bin('3006020101020101').'x'))->toBeNull()
        ->and(EcdsaSignature::toRaw(hex2bin('3026022100'.str_repeat('ff', 32).'020101')))->not->toBeNull()
        ->and(EcdsaSignature::toRaw(hex2bin('3026022101'.str_repeat('ff', 32).'020101')))->toBeNull()
        ->and(EcdsaSignature::toDer(''))->toBeNull()
        ->and(EcdsaSignature::toDer('abc'))->toBeNull();
});
