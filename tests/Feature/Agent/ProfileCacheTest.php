<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Support\ProfileCache;
use RefactorCircus\Barker\Protocol;

function cachedProfile(string $uri = AGENT_TEST_PROFILE, int $maxAge = 300): PlatformProfile
{
    return new PlatformProfile($uri, Protocol::VERSION, allPlatformCapabilities(), [['kid' => 'k1']], $maxAge, new DateTimeImmutable);
}

it('clamps the TTL between 60 seconds and agent.max_ttl', function (int $maxAge, int $maxTtl, int $ttl) {
    config(['barker.agent.max_ttl' => $maxTtl]);

    expect(app(ProfileCache::class)->ttl(cachedProfile(maxAge: $maxAge)))->toBe($ttl);
})->with([
    'no-store or no Cache-Control' => [0, 300, 60],
    'under the floor' => [30, 300, 60],
    'within' => [120, 300, 120],
    'over the ceiling' => [86_400, 300, 300],
    'a ceiling under the floor' => [120, 10, 60],
]);

it('keeps a profile for its TTL and no longer', function () {
    $cache = app(ProfileCache::class);
    $cache->put(cachedProfile(maxAge: 0));

    expect($cache->get(AGENT_TEST_PROFILE)?->toArray())->toBe(cachedProfile(maxAge: 0)->toArray() + [])
        ->and($cache->get(AGENT_TEST_PROFILE)?->keys)->toBe([['kid' => 'k1']]);

    $this->travel(59)->seconds();
    expect($cache->get(AGENT_TEST_PROFILE))->not->toBeNull();

    $this->travel(2)->seconds();
    expect($cache->get(AGENT_TEST_PROFILE))->toBeNull();
});

it('evicts the least recently used profile past agent.cache_size', function () {
    config(['barker.agent.cache_size' => 2]);
    $cache = app(ProfileCache::class);

    $cache->put(cachedProfile('https://a.example/ucp'));
    $this->travel(1)->seconds();
    $cache->put(cachedProfile('https://b.example/ucp'));
    $this->travel(1)->seconds();
    $cache->get('https://a.example/ucp');
    $this->travel(1)->seconds();
    $cache->put(cachedProfile('https://c.example/ucp'));

    expect($cache->get('https://a.example/ucp'))->not->toBeNull()
        ->and($cache->get('https://b.example/ucp'))->toBeNull()
        ->and($cache->get('https://c.example/ucp'))->not->toBeNull();
});

it('uses agent.cache_store', function () {
    config(['cache.stores.agents' => ['driver' => 'array'], 'barker.agent.cache_store' => 'agents']);
    app(ProfileCache::class)->put(cachedProfile());

    expect(Cache::store('agents')->has(ProfileCache::PREFIX.'profile:'.hash('sha256', AGENT_TEST_PROFILE)))->toBeTrue()
        ->and(Cache::store('array')->has(ProfileCache::PREFIX.'profile:'.hash('sha256', AGENT_TEST_PROFILE)))->toBeFalse();
});

it('allows one forced refresh per origin per 60 seconds', function () {
    $cache = app(ProfileCache::class);
    $cache->put(cachedProfile());

    expect($cache->refreshOnce(AGENT_TEST_PROFILE))->toBeTrue()
        ->and($cache->get(AGENT_TEST_PROFILE))->toBeNull()
        ->and($cache->refreshOnce(AGENT_TEST_PROFILE))->toBeFalse()
        ->and($cache->refreshOnce('https://platform.example/other-profile'))->toBeFalse()
        ->and($cache->refreshOnce('https://elsewhere.example/ucp'))->toBeTrue();

    $this->travel(61)->seconds();

    expect($cache->refreshOnce(AGENT_TEST_PROFILE))->toBeTrue();
});

it('forgets a profile', function () {
    $cache = app(ProfileCache::class);
    $cache->put(cachedProfile());
    $cache->forget(AGENT_TEST_PROFILE);

    expect($cache->get(AGENT_TEST_PROFILE))->toBeNull();
});
