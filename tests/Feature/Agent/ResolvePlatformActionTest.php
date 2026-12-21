<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use RefactorCircus\Barker\Domains\Agent\Actions\ResolvePlatformAction;
use RefactorCircus\Barker\Domains\Agent\Contracts\PlatformRegistry;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Barker\Domains\Agent\Jobs\ResolveProfileJob;
use RefactorCircus\Barker\Domains\Agent\Support\ConfigPlatformRegistry;
use RefactorCircus\Barker\Domains\Agent\Support\ProfileCache;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

function resolvePlatform(string $uri = AGENT_TEST_PROFILE, bool $refresh = false): PlatformProfile
{
    return app(ResolvePlatformAction::class)->execute(new ResolvePlatformData($uri, $refresh));
}

function expectResolveError(string $code, int $status, ?int $retryAfter = null, string $uri = AGENT_TEST_PROFILE): void
{
    expect(fn () => resolvePlatform($uri))->toThrow(function (ProtocolErrorException $exception) use ($code, $status, $retryAfter) {
        expect($exception->ucpCode)->toBe($code)
            ->and($exception->status)->toBe($status)
            ->and($exception->retryAfter)->toBe($retryAfter);
    });
}

it('fetches once and then serves the cached profile', function () {
    fakePlatform();

    resolvePlatform();
    resolvePlatform();

    Http::assertSentCount(1);
});

it('refetches when a refresh is forced', function () {
    fakePlatform();

    resolvePlatform();
    resolvePlatform(refresh: true);

    Http::assertSentCount(2);
});

it('throttles uncached fetches past agent.discovery_per_minute', function () {
    config(['barker.agent.discovery_per_minute' => 2]);
    fakeHostResolver(['a.example' => [AGENT_TEST_ADDRESS], 'b.example' => [AGENT_TEST_ADDRESS], 'c.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake(['*' => Http::response(platformProfileBody())]);

    resolvePlatform('https://a.example/ucp');
    resolvePlatform('https://b.example/ucp');

    expect(fn () => resolvePlatform('https://c.example/ucp'))->toThrow(function (ProtocolErrorException $exception) {
        expect($exception->ucpCode)->toBe('discovery_throttled')
            ->and($exception->status)->toBe(503)
            ->and($exception->retryAfter)->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    });

    // Cached profiles never touch the budget.
    expect(resolvePlatform('https://a.example/ucp')->uri)->toBe('https://a.example/ucp');
    Http::assertSentCount(2);
});

it('lets pre-approved profiles skip the rate limit', function () {
    config(['barker.agent.discovery_per_minute' => 1, 'barker.agent.trusted_profiles' => ['https://b.example/ucp']]);
    fakeHostResolver(['a.example' => [AGENT_TEST_ADDRESS], 'b.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake(['*' => Http::response(platformProfileBody())]);

    resolvePlatform('https://a.example/ucp');

    expect(resolvePlatform('https://b.example/ucp')->uri)->toBe('https://b.example/ucp');
});

it('backs off a failing profile exponentially, from 30 s to 15 min', function () {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => Http::response('', 500)]);

    $delays = [];

    for ($attempt = 0; $attempt < 7; $attempt++) {
        expectResolveError('profile_unreachable', 424);
        $retry = null;

        try {
            resolvePlatform();
        } catch (ProtocolErrorException $exception) {
            expect($exception->ucpCode)->toBe('discovery_throttled')->and($exception->status)->toBe(503);
            $retry = $exception->retryAfter;
        }

        $delays[] = $retry;
        $this->travel((int) $retry)->seconds();
    }

    expect($delays)->toBe([30, 60, 120, 240, 480, 900, 900]);
    Http::assertSentCount(7);
});

it('clears the backoff after a success', function () {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fakeSequence(AGENT_TEST_PROFILE)
        ->push('', 500)
        ->push(platformProfileBody())
        ->push('', 500);

    expectResolveError('profile_unreachable', 424);
    $this->travel(30)->seconds();
    resolvePlatform();
    app(ProfileCache::class)->forget(AGENT_TEST_PROFILE);

    expectResolveError('profile_unreachable', 424);
    expectResolveError('discovery_throttled', 503, 30);
});

it('backs off a malformed profile too', function () {
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => Http::response('nope')]);

    expectResolveError('profile_malformed', 422);
    expectResolveError('discovery_throttled', 503, 30);
});

it('discovers asynchronously: 503 with Retry-After 2, then the cached profile', function () {
    config(['barker.agent.async_discovery' => true]);
    Bus::fake();
    fakePlatform();

    expectResolveError('discovery_pending', 503, 2);

    Bus::assertDispatched(ResolveProfileJob::class, fn (ResolveProfileJob $job): bool => $job->profile === AGENT_TEST_PROFILE);
    Http::assertNothingSent();

    (new ResolveProfileJob(AGENT_TEST_PROFILE))->handle(app(ResolvePlatformAction::class));

    expect(resolvePlatform()->uri)->toBe(AGENT_TEST_PROFILE);
    Http::assertSentCount(1);
});

it('records a failed asynchronous discovery for backoff', function () {
    config(['barker.agent.async_discovery' => true]);
    Bus::fake();
    fakeHostResolver(['platform.example' => [AGENT_TEST_ADDRESS]]);
    Http::fake([AGENT_TEST_PROFILE => Http::response('', 500)]);

    (new ResolveProfileJob(AGENT_TEST_PROFILE))->handle(app(ResolvePlatformAction::class));

    expectResolveError('discovery_throttled', 503, 30);
});

it('uses the config registry by default', function () {
    expect(app(PlatformRegistry::class))->toBeInstanceOf(ConfigPlatformRegistry::class);
});

it('refuses profiles off the allowlist', function () {
    config(['barker.agent.trust' => 'allowlist', 'barker.agent.trusted_profiles' => ['HTTPS://Platform.Example/.well-known/ucp/']]);
    fakePlatform();
    fakePlatform(uri: 'https://other.example/ucp');

    expect(resolvePlatform()->uri)->toBe(AGENT_TEST_PROFILE);

    expectResolveError('profile_not_trusted', 403, uri: 'https://other.example/ucp');
    Http::assertSentCount(1);
});

it('refuses an unknown trust mode, naming the key', function () {
    config(['barker.agent.trust' => 'everyone']);

    expect(fn () => resolvePlatform())->toThrow(InvalidConfigurationException::class, 'barker.agent.trust');
});
