<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;

/**
 * Fetched platform profiles, in the `agent.cache_store` store (the default
 * store when null):
 *
 * - each lives `clamp(max-age, 60, agent.max_ttl)` seconds, so at least
 *   60 even when the profile said `no-store` or nothing;
 * - at most `agent.cache_size` are kept: an index of last use evicts the
 *   least recently used;
 * - `refreshOnce()` allows one forced refetch per origin per 60 s (the
 *   unknown-`keyid` refresh).
 *
 * Profiles are stored as plain arrays, never serialised objects.
 */
final readonly class ProfileCache
{
    public const int TTL_FLOOR = 60;

    public const string PREFIX = 'barker:agent:';

    private const string INDEX = self::PREFIX.'profiles';

    public function __construct(
        private Factory $cache,
        private Repository $config,
    ) {}

    /**
     * The cached profile, marking it used; null when it is not cached.
     */
    public function get(string $uri): ?PlatformProfile
    {
        $profile = PlatformProfile::fromArray($this->store()->get(self::key($uri)));

        if ($profile === null) {
            return null;
        }

        $index = $this->index();
        $index[self::hash($uri)] = $this->now();
        $this->store()->forever(self::INDEX, $index);

        return $profile;
    }

    /**
     * Cache the profile for its TTL, evicting the least recently used
     * profiles past `agent.cache_size`.
     */
    public function put(PlatformProfile $profile): void
    {
        $store = $this->store();
        $store->put(self::key($profile->uri), $profile->toArray(), $this->ttl($profile));

        $index = $this->index();
        $index[self::hash($profile->uri)] = $this->now();
        asort($index);

        $size = max(1, (int) $this->config->get('barker.agent.cache_size', 1000));

        while (count($index) > $size) {
            $oldest = (string) array_key_first($index);
            unset($index[$oldest]);
            $store->forget(self::PREFIX.'profile:'.$oldest);
        }

        $store->forever(self::INDEX, $index);
    }

    public function forget(string $uri): void
    {
        $this->store()->forget(self::key($uri));

        $index = $this->index();
        unset($index[self::hash($uri)]);
        $this->store()->forever(self::INDEX, $index);
    }

    /**
     * Whether a forced refetch of the profile is allowed now: once per
     * origin per 60 s. When it is, the cached copy is dropped.
     */
    public function refreshOnce(string $uri): bool
    {
        $allowed = $this->store()->add(self::PREFIX.'refresh:'.hash('sha256', PlatformProfile::originOf($uri)), true, self::TTL_FLOOR);

        if ($allowed) {
            $this->forget($uri);
        }

        return $allowed;
    }

    /**
     * The seconds the profile is cached: `clamp(maxAge, 60, agent.max_ttl)`.
     */
    public function ttl(PlatformProfile $profile): int
    {
        $ceiling = max(self::TTL_FLOOR, (int) $this->config->get('barker.agent.max_ttl', 300));

        return min(max($profile->maxAge, self::TTL_FLOOR), $ceiling);
    }

    /**
     * The cache store profiles, the budget and backoff live in.
     */
    public function store(): Cache
    {
        $store = $this->config->get('barker.agent.cache_store');

        return $this->cache->store(is_string($store) && $store !== '' ? $store : null);
    }

    /**
     * @return array<string, float>
     */
    private function index(): array
    {
        $index = $this->store()->get(self::INDEX);

        return is_array($index) ? array_filter($index, is_float(...)) : [];
    }

    private function now(): float
    {
        return (float) Carbon::now()->format('U.u');
    }

    private static function key(string $uri): string
    {
        return self::PREFIX.'profile:'.self::hash($uri);
    }

    private static function hash(string $uri): string
    {
        return hash('sha256', $uri);
    }
}
