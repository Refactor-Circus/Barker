<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Domains\Signing\Contracts\Signer;
use RefactorCircus\Barker\Domains\Signing\Contracts\Verifier;
use RefactorCircus\Barker\Domains\Signing\Support\ConfigKeyStore;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageSigner;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageVerifier;

it('binds the default key store, signer and verifier as singletons', function (string $contract, string $default): void {
    expect(app($contract))->toBeInstanceOf($default)
        ->and(app($contract))->toBe(app($contract));
})->with([
    [KeyStore::class, ConfigKeyStore::class],
    [Signer::class, HttpMessageSigner::class],
    [Verifier::class, HttpMessageVerifier::class],
]);

it('registers the key commands', function (): void {
    expect(Artisan::all())->toHaveKeys(['barker:keys:generate', 'barker:keys:check']);
});
