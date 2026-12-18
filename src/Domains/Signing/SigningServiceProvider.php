<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing;

use RefactorCircus\Barker\Domains\Signing\Console\CheckKeysCommand;
use RefactorCircus\Barker\Domains\Signing\Console\GenerateKeyCommand;
use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Domains\Signing\Contracts\Signer;
use RefactorCircus\Barker\Domains\Signing\Contracts\Verifier;
use RefactorCircus\Barker\Domains\Signing\Support\ConfigKeyStore;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageSigner;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageVerifier;
use RefactorCircus\Keystone\Support\ServiceProvider;

/**
 * The Signing domain: the business's keys, the RFC 9421 signer and
 * verifier, and the key commands. A host's own bindings win.
 */
final class SigningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singletonIf(KeyStore::class, ConfigKeyStore::class);
        $this->app->singletonIf(Signer::class, HttpMessageSigner::class);
        $this->app->singletonIf(Verifier::class, HttpMessageVerifier::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GenerateKeyCommand::class, CheckKeysCommand::class]);
        }
    }
}
