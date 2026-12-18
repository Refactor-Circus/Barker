<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * The fixed discovery footprint for platforms the business does not know
 * yet, kept in the profile cache store:
 *
 * - a global limit of `agent.discovery_per_minute` uncached fetches,
 *   across every platform;
 * - an exponential backoff per profile URI after a failed fetch: 30 s,
 *   doubling to 15 min, cleared by a success.
 *
 * Past either, the answer is 503 `discovery_throttled` with `Retry-After`.
 */
final readonly class DiscoveryBudget
{
    public const int BACKOFF_START = 30;

    public const int BACKOFF_MAX = 900;

    public const string CODE = 'discovery_throttled';

    private const string LIMITER_KEY = ProfileCache::PREFIX.'discovery';

    public function __construct(
        private ProfileCache $cache,
        private Repository $config,
    ) {}

    /**
     * Refuse a fetch of the URI while it is backing off.
     *
     * @throws ProtocolErrorException 503 `discovery_throttled`
     */
    public function assertNotBackingOff(string $uri): void
    {
        $backoff = $this->backoff($uri);

        if ($backoff !== null && $backoff['until'] > $this->now()) {
            throw self::throttled($backoff['until'] - $this->now());
        }
    }

    /**
     * Take one fetch from the global per-minute budget.
     *
     * @throws ProtocolErrorException 503 `discovery_throttled` when it is spent
     */
    public function consume(): void
    {
        $limiter = new RateLimiter($this->cache->store());
        $perMinute = max(1, (int) $this->config->get('barker.agent.discovery_per_minute', 60));

        if ($limiter->tooManyAttempts(self::LIMITER_KEY, $perMinute)) {
            throw self::throttled(max(1, $limiter->availableIn(self::LIMITER_KEY)));
        }

        $limiter->hit(self::LIMITER_KEY, 60);
    }

    /**
     * Start or double the URI's backoff after a failed fetch.
     */
    public function recordFailure(string $uri): void
    {
        $previous = $this->backoff($uri);
        $delay = $previous === null ? self::BACKOFF_START : min($previous['delay'] * 2, self::BACKOFF_MAX);

        $this->cache->store()->put(self::key($uri), ['delay' => $delay, 'until' => $this->now() + $delay], self::BACKOFF_MAX * 2);
    }

    public function recordSuccess(string $uri): void
    {
        $this->cache->store()->forget(self::key($uri));
    }

    /**
     * @return array{delay: int, until: int}|null
     */
    private function backoff(string $uri): ?array
    {
        $backoff = $this->cache->store()->get(self::key($uri));

        if (! is_array($backoff) || ! is_int($backoff['delay'] ?? null) || ! is_int($backoff['until'] ?? null)) {
            return null;
        }

        return ['delay' => $backoff['delay'], 'until' => $backoff['until']];
    }

    private static function throttled(int $retryAfter): ProtocolErrorException
    {
        $content = __('barker::agent.discovery_throttled');

        return ProtocolErrorException::unavailable(self::CODE, max(1, $retryAfter), is_string($content) ? $content : null);
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private static function key(string $uri): string
    {
        return ProfileCache::PREFIX.'backoff:'.hash('sha256', $uri);
    }
}
