<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Agent\Support\SafeProfileFetcher;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;

function fetchProfile(string $uri = AGENT_TEST_PROFILE): mixed
{
    return app(ProfileFetcher::class)->fetch($uri);
}

function expectProfileError(string $code, int $status, string $uri = AGENT_TEST_PROFILE): void
{
    expect(fn () => fetchProfile($uri))->toThrow(function (ProtocolErrorException $exception) use ($code, $status) {
        expect($exception->ucpCode)->toBe($code)->and($exception->status)->toBe($status);
    });
}

it('is the default fetcher', function () {
    expect(app(ProfileFetcher::class))->toBeInstanceOf(SafeProfileFetcher::class);
});

it('fetches and reads a platform profile', function () {
    $jwk = publicJwkFor(testSigningKeyPem());
    fakePlatform(keys: [$jwk]);

    $profile = fetchProfile();

    expect($profile->uri)->toBe(AGENT_TEST_PROFILE)
        ->and($profile->version)->toBe(Protocol::VERSION)
        ->and($profile->capabilities)->toBe(allPlatformCapabilities())
        ->and($profile->keys)->toBe([$jwk])
        ->and($profile->maxAge)->toBe(300)
        ->and($profile->host())->toBe('platform.example');
});

it('pins the connection to the checked address, without redirects or proxy', function () {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    $sent = null;

    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent = $options;

        return Http::response(platformProfileBody(), 200, ['Cache-Control' => 'public, max-age=120']);
    });

    fetchProfile();

    expect($sent)->toMatchArray([
        'allow_redirects' => false,
        'proxy' => '',
        'connect_timeout' => 2,
        'timeout' => 3,
        'stream' => true,
    ])->and($sent['curl'] ?? null)->toBe([CURLOPT_RESOLVE => ['platform.example:443:'.AGENT_TEST_ADDRESS]]);
});

it('refuses a host with any special-purpose address, and logs why', function (array $addresses) {
    Log::spy();
    fakeHostResolver(['platform.example' => $addresses]);
    Http::fake();

    expectProfileError('profile_unreachable', 424);

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->with('barker.profile_unreachable', ['profile_host' => 'platform.example', 'reason' => 'special_purpose_address']);
})->with([
    'loopback' => [['127.0.0.1']],
    'metadata' => [['169.254.169.254']],
    'one bad among good' => [[AGENT_TEST_ADDRESS, '10.0.0.5']],
    'v6 unique local' => [['fd00::1']],
    'v4-mapped' => [['::ffff:192.168.0.1']],
]);

it('refuses a host that does not resolve', function () {
    fakeHostResolver([]);
    Http::fake();

    expectProfileError('profile_unreachable', 424);
    Http::assertNothingSent();
});

it('refuses URLs it must never fetch', function (string $uri) {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS], '93.184.215.14' => [AGENT_TEST_ADDRESS]]);
    Http::fake();

    expectProfileError('invalid_profile_url', 400, $uri);
    Http::assertNothingSent();
})->with([
    'http' => ['http://platform.example/.well-known/ucp'],
    'IP literal' => ['https://93.184.215.14/.well-known/ucp'],
    'IPv6 literal' => ['https://[2606:4700::1]/.well-known/ucp'],
    'userinfo' => ['https://me@platform.example/.well-known/ucp'],
    'fragment' => ['https://platform.example/.well-known/ucp#x'],
    'single label' => ['https://localhost/.well-known/ucp'],
]);

it('never follows a redirect', function () {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data'])]);

    expectProfileError('profile_unreachable', 424);
    Http::assertSentCount(1);
});

it('answers profile_unreachable for a failed fetch', function (Closure $response) {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => $response]);

    expectProfileError('profile_unreachable', 424);
})->with([
    '500' => [fn () => Http::response('oops', 500)],
    '404' => [fn () => Http::response('', 404)],
    'timeout' => [fn () => Http::failedConnection()],
]);

it('stops reading past the size bound', function () {
    config(['barker.agent.max_profile_bytes' => 131_072]);
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    $body = json_encode([...platformProfileBody(), 'padding' => str_repeat('a', 140_000)], JSON_THROW_ON_ERROR);
    Http::fake([AGENT_TEST_PROFILE => Http::response($body, 200, ['Content-Type' => 'application/json'])]);

    expectProfileError('profile_unreachable', 424);
});

it('never lowers the size bound under 128 KiB', function () {
    config(['barker.agent.max_profile_bytes' => 10]);
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    $body = json_encode([...platformProfileBody(), 'padding' => str_repeat('a', 100_000)], JSON_THROW_ON_ERROR);
    Http::fake([AGENT_TEST_PROFILE => Http::response($body)]);

    expect(fetchProfile()->version)->toBe(Protocol::VERSION);
});

it('answers profile_malformed for a body that is not a platform profile', function (mixed $body) {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => Http::response($body)]);

    expectProfileError('profile_malformed', 422);
})->with([
    'not JSON' => ['<html>'],
    'a list' => [[1, 2]],
    'no ucp' => [['keys' => []]],
    'no version' => [['ucp' => ['services' => (object) [], 'payment_handlers' => (object) []]]],
    'a non-date version' => [['ucp' => ['version' => 'latest', 'services' => (object) [], 'payment_handlers' => (object) []]]],
    'no services' => [['ucp' => ['version' => '2026-08-25', 'payment_handlers' => (object) []]]],
    'no payment handlers' => [['ucp' => ['version' => '2026-08-25', 'services' => (object) []]]],
    'capabilities a list' => [['ucp' => ['version' => '2026-08-25', 'services' => (object) [], 'payment_handlers' => (object) [], 'capabilities' => [['version' => '2026-08-25']]]]],
    'capability not an array' => [['ucp' => ['version' => '2026-08-25', 'services' => (object) [], 'payment_handlers' => (object) [], 'capabilities' => ['dev.ucp.shopping.catalog.search' => ['version' => '2026-08-25']]]]],
    'entry without version' => [['ucp' => ['version' => '2026-08-25', 'services' => (object) [], 'payment_handlers' => (object) [], 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['spec' => 'x']]]]]],
    'keys an object' => [['ucp' => ['version' => '2026-08-25', 'services' => (object) [], 'payment_handlers' => (object) []], 'keys' => ['kid' => 'x']]],
]);

it('accepts a minimal profile and keeps unknown keys out of the way', function () {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => Http::response(['ucp' => ['version' => '2026-08-25', 'services' => (object) [], 'payment_handlers' => (object) []], 'keys' => ['junk', ['kid' => 'k', 'kty' => 'RSA']]])]);

    $profile = fetchProfile();

    expect($profile->capabilities)->toBe([])
        ->and($profile->keys)->toBe([['kid' => 'k', 'kty' => 'RSA']])
        ->and($profile->maxAge)->toBe(0);
});
