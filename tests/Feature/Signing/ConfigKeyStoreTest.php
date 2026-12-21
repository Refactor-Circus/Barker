<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyStatus;
use RefactorCircus\Barker\Domains\Signing\Support\ConfigKeyStore;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;

/**
 * @param  list<mixed>  $entries
 */
function keyStoreWith(array $entries): KeyStore
{
    config()->set('barker.signing.keys', $entries);

    return new ConfigKeyStore;
}

function rsaPrivatePem(): string
{
    openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $pem);

    return $pem;
}

it('publishes nothing without keys', function (): void {
    $store = keyStoreWith([]);

    expect($store->published())->toBe([])
        ->and($store->active())->toBeNull();
});

it('publishes every valid key, the active one first', function (): void {
    $store = keyStoreWith([
        ['pem' => testSigningKeyPem('ed25519'), 'status' => 'retiring', 'created_at' => '2026-01-01'],
        ['pem' => testSigningKeyPem(), 'status' => 'active', 'created_at' => '2026-12-01'],
    ]);

    $published = $store->published();

    expect($published)->toHaveCount(2)
        ->and($published[0]->kid)->toBe(publicJwkFor(testSigningKeyPem())['kid'])
        ->and($published[0]->status)->toBe(KeyStatus::Active)
        ->and($published[0]->createdAt?->toDateString())->toBe('2026-12-01')
        ->and($published[1]->status)->toBe(KeyStatus::Retiring)
        ->and($store->active()?->kid)->toBe($published[0]->kid);
});

it('reads a key from its path, with pem winning over path', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'barker-key');
    file_put_contents($path, testSigningKeyPem('ed25519'));

    try {
        expect(keyStoreWith([['path' => $path, 'status' => 'active']])->active()?->kid)->toBe(publicJwkFor(testSigningKeyPem('ed25519'))['kid'])
            ->and(keyStoreWith([['pem' => testSigningKeyPem(), 'path' => $path, 'status' => 'active']])->active()?->kid)->toBe(publicJwkFor(testSigningKeyPem())['kid']);
    } finally {
        unlink($path);
    }
});

it('has no active key while every key is retiring', function (): void {
    $store = keyStoreWith([['pem' => testSigningKeyPem(), 'status' => 'retiring']]);

    expect($store->published())->toHaveCount(1)
        ->and($store->active())->toBeNull();
});

it('skips an unusable key with one warning naming its index, never its material', function (array $entry): void {
    Log::spy();
    $pem = is_string($entry['pem'] ?? null) ? $entry['pem'] : 'no pem';

    $published = keyStoreWith([['pem' => testSigningKeyPem(), 'status' => 'active'], $entry])->published();

    expect($published)->toHaveCount(1);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'barker.signing.keys.1')
            && $context === ['index' => 1]
            && ! str_contains($message, 'PRIVATE KEY')
            && ! str_contains($message, $pem),
    );
})->with([
    'unreadable pem' => [['pem' => 'not a key', 'status' => 'active']],
    'unsupported type' => [fn (): array => ['pem' => rsaPrivatePem(), 'status' => 'retiring']],
    'missing file' => [['path' => '/nonexistent/barker.pem', 'status' => 'retiring']],
    'no material' => [['status' => 'retiring']],
    'unknown status' => [fn (): array => ['pem' => testSigningKeyPem('ed25519'), 'status' => 'primary']],
    'bad created_at' => [fn (): array => ['pem' => testSigningKeyPem('ed25519'), 'status' => 'retiring', 'created_at' => 'not a date']],
    'not an array' => [['oops']],
]);

it('skips Ed25519 keys without sodium', function (): void {
    Log::spy();

    expect(keyStoreWith([['pem' => "-----BEGIN PRIVATE KEY-----\nMC4CAQAwBQYDK2VwBCIEIJ+DYvh6SEqVTm50DFtMDoQikTmiCqirVv9mWG9qfSnF\n-----END PRIVATE KEY-----\n", 'status' => 'active']])->published())->toBe([]);

    Log::shouldHaveReceived('warning')->once();
})->skip(extension_loaded('sodium'), 'ext-sodium is loaded');

it('throws naming barker.signing.keys when more than one key is active', function (): void {
    keyStoreWith([
        ['pem' => testSigningKeyPem(), 'status' => 'active'],
        ['pem' => testSigningKeyPem('ed25519'), 'status' => 'active'],
    ])->published();
})->throws(InvalidSigningKeyException::class, 'barker.signing.keys');

it('lists a key configured twice once', function (): void {
    expect(keyStoreWith([
        ['pem' => testSigningKeyPem(), 'status' => 'active'],
        ['pem' => testSigningKeyPem(), 'status' => 'retiring'],
    ])->published())->toHaveCount(1);
});

it('reloads when the config changes', function (): void {
    $store = keyStoreWith([]);
    expect($store->active())->toBeNull();

    config()->set('barker.signing.keys', [['pem' => testSigningKeyPem(), 'status' => 'active']]);

    expect($store->active())->not->toBeNull();
});
