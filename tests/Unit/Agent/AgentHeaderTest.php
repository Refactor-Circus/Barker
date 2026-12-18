<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Data\AgentHeader;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

it('reads the profile String of the UCP-Agent dictionary', function (string $header, string $profile) {
    expect(AgentHeader::parse($header))->toBe($profile);
})->with([
    'bare' => ['profile="https://platform.example/.well-known/ucp"', 'https://platform.example/.well-known/ucp'],
    'with other members' => ['version="2026-08-25", profile="https://platform.example/p.json";x=1', 'https://platform.example/p.json'],
    'with a port and query' => ['profile="https://platform.example:8443/ucp?v=1"', 'https://platform.example:8443/ucp?v=1'],
]);

it('refuses a header that is not a valid profile', function (string $header) {
    expect(fn () => AgentHeader::parse($header))->toThrow(function (ProtocolErrorException $exception) {
        expect($exception->ucpCode)->toBe('invalid_profile_url')
            ->and($exception->status)->toBe(400)
            ->and($exception->rpcCode)->toBe(ProtocolErrorException::RPC_DISCOVERY);
    });
})->with([
    'empty' => [''],
    'not a dictionary' => ['https://platform.example/ucp'],
    'no profile member' => ['agent="https://platform.example/ucp"'],
    'a token, not a String' => ['profile=https'],
    'an inner list' => ['profile=("https://platform.example/ucp")'],
    'a byte sequence' => ['profile=:aGVsbG8=:'],
    'http' => ['profile="http://platform.example/ucp"'],
    'relative' => ['profile="/.well-known/ucp"'],
    'userinfo' => ['profile="https://user:pass@platform.example/ucp"'],
    'fragment' => ['profile="https://platform.example/ucp#keys"'],
    'no host' => ['profile="https:///ucp"'],
    'too long' => ['profile="https://platform.example/'.str_repeat('a', 2048).'"'],
    'malformed' => ['profile="https://platform.example/ucp'],
]);

it('accepts exactly 2,048 characters', function () {
    $uri = 'https://platform.example/'.str_repeat('a', 2048 - strlen('https://platform.example/'));

    expect(AgentHeader::validate($uri))->toBe($uri);
});

it('tells DNS names from IP literals', function (string $host, bool $hostname) {
    expect(AgentHeader::isHostname($host))->toBe($hostname);
})->with([
    ['platform.example', true],
    ['a-b.c.example', true],
    ['localhost', false],
    ['93.184.215.14', false],
    ['[2001:4860::1]', false],
    ['-bad.example', false],
    ['under_score.example', false],
]);
