<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;

it('prints a new key, its kid and a config entry, and exits 0', function (string $type): void {
    $exitCode = Artisan::call('barker:keys:generate', ['--type' => $type]);
    $output = Artisan::output();

    preg_match('/-----BEGIN PRIVATE KEY-----.+?-----END PRIVATE KEY-----/s', $output, $pem);

    expect($exitCode)->toBe(0)
        ->and($pem)->toHaveCount(1)
        ->and($output)->toContain('kid: '.SigningKey::fromPem($pem[0])->kid)
        ->and($output)->toContain("'status' => 'active'");
})->with(['ec', 'ed25519']);

it('defaults to an EC key', function (): void {
    Artisan::call('barker:keys:generate');

    preg_match('/-----BEGIN PRIVATE KEY-----.+?-----END PRIVATE KEY-----/s', Artisan::output(), $pem);

    expect(SigningKey::fromPem($pem[0])->algorithm())->toBe('ES256');
});

it('refuses an unknown key type', function (): void {
    $this->artisan('barker:keys:generate', ['--type' => 'rsa'])
        ->expectsOutputToContain('Unknown key type [rsa]')
        ->assertExitCode(2);
});

it('warns and exits 1 when the active key is past rotation_days', function (): void {
    config()->set('barker.signing.keys', [['pem' => testSigningKeyPem(), 'status' => 'active', 'created_at' => now()->subDays(91)->toDateString()]]);

    $this->artisan('barker:keys:check')
        ->expectsOutputToContain('Rotate it')
        ->assertExitCode(1);
});

it('honours a configured rotation_days', function (): void {
    config()->set('barker.signing.rotation_days', 7);
    config()->set('barker.signing.keys', [['pem' => testSigningKeyPem(), 'status' => 'active', 'created_at' => now()->subDays(10)->toDateString()]]);

    $this->artisan('barker:keys:check')->assertExitCode(1);
});

it('exits 0 for a key within rotation_days', function (): void {
    config()->set('barker.signing.keys', [
        ['pem' => testSigningKeyPem(), 'status' => 'active', 'created_at' => now()->subDays(30)->toDateString()],
        ['pem' => testSigningKeyPem('ed25519'), 'status' => 'retiring', 'created_at' => now()->subDays(400)->toDateString()],
    ]);

    $this->artisan('barker:keys:check')
        ->expectsOutputToContain('30 days ago')
        ->assertExitCode(0);
});

it('exits 0 without an active key or without a created_at', function (array $keys, string $output): void {
    config()->set('barker.signing.keys', $keys);

    $this->artisan('barker:keys:check')
        ->expectsOutputToContain($output)
        ->assertExitCode(0);
})->with([
    'no keys' => [[], 'No signing key is active'],
    'no created_at' => [fn (): array => [['pem' => testSigningKeyPem(), 'status' => 'active']], 'no created_at'],
]);

it('fails when more than one key is active', function (): void {
    config()->set('barker.signing.keys', [
        ['pem' => testSigningKeyPem(), 'status' => 'active'],
        ['pem' => testSigningKeyPem('ed25519'), 'status' => 'active'],
    ]);

    $this->artisan('barker:keys:check')
        ->expectsOutputToContain('barker.signing.keys')
        ->assertExitCode(1);
});

it('writes no file: the key is printed only', function (): void {
    $snapshot = fn (): array => collect([base_path(), storage_path(), config_path()])
        ->flatMap(fn (string $dir): array => is_dir($dir) ? File::allFiles($dir) : [])
        ->map(fn (SplFileInfo $file): string => $file->getPathname().'@'.$file->getMTime())
        ->sort()->values()->all();

    $before = $snapshot();

    Artisan::call('barker:keys:generate');

    expect($snapshot())->toBe($before);
});
