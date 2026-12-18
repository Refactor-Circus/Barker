<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use RefactorCircus\Barker\Domains\Identity\Contracts\AgentBinding;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Support\ConfigAgentBinding;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;

function bindingIdentity(?string $clientId): Identity
{
    return new Identity(null, [], [], $clientId, 'https://as.test', 'barker-rest');
}

beforeEach(function () {
    config(['barker.identity.binding.clients' => [
        'mapped-by-uri' => ['https://platform.example/.well-known/ucp'],
        'mapped-by-host' => ['Platform.Example'],
    ]]);
});

it('is the default AgentBinding', function () {
    expect(app(AgentBinding::class))->toBeInstanceOf(ConfigAgentBinding::class);
});

it('decides by mode, client mapping and profile', function (string $mode, ?string $clientId, string $profile, bool $allowed) {
    config(['barker.identity.binding.mode' => $mode]);

    expect(app(AgentBinding::class)->allows(bindingIdentity($clientId), $profile))->toBe($allowed);
})->with([
    'registered: mapped uri matches' => ['registered', 'mapped-by-uri', 'https://platform.example/.well-known/ucp', true],
    'registered: mapped uri matches, case and slash aside' => ['registered', 'mapped-by-uri', 'HTTPS://PLATFORM.example/.well-known/ucp/', true],
    'registered: mapped uri differs' => ['registered', 'mapped-by-uri', 'https://platform.example/other', false],
    'registered: mapped host matches' => ['registered', 'mapped-by-host', 'https://platform.example/any/profile', true],
    'registered: mapped host differs' => ['registered', 'mapped-by-host', 'https://evil.example/.well-known/ucp', false],
    'registered: unmapped client allowed' => ['registered', 'stranger', 'https://evil.example/.well-known/ucp', true],
    'registered: no client allowed' => ['registered', null, 'https://evil.example/.well-known/ucp', true],
    'strict: mapped host matches' => ['strict', 'mapped-by-host', 'https://platform.example/.well-known/ucp', true],
    'strict: mapped host differs' => ['strict', 'mapped-by-host', 'https://evil.example/.well-known/ucp', false],
    'strict: unmapped client refused' => ['strict', 'stranger', 'https://platform.example/.well-known/ucp', false],
    'strict: no client refused' => ['strict', null, 'https://platform.example/.well-known/ucp', false],
    'off: mapped mismatch allowed' => ['off', 'mapped-by-uri', 'https://evil.example/.well-known/ucp', true],
    'off: unmapped allowed' => ['off', 'stranger', 'https://evil.example/.well-known/ucp', true],
]);

it('logs an unverified binding for an unmapped client in registered mode', function () {
    Log::spy();

    app(AgentBinding::class)->allows(bindingIdentity('stranger'), 'https://Agent.Example/.well-known/ucp');

    Log::shouldHaveReceived('info')->once()->with('barker.binding_unverified', ['client_id' => 'stranger', 'profile_host' => 'agent.example']);
});

it('refuses an unknown mode, naming the key', function () {
    config(['barker.identity.binding.mode' => 'same_site']);

    app(AgentBinding::class)->allows(bindingIdentity('stranger'), 'https://platform.example/.well-known/ucp');
})->throws(InvalidConfigurationException::class, 'barker.identity.binding.mode');
