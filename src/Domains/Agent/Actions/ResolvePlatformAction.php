<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Actions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Agent\Contracts\PlatformRegistry;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Barker\Domains\Agent\Events\PlatformResolvedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\PlatformResolvingActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\PlatformResolvingFailedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Jobs\ResolveProfileJob;
use RefactorCircus\Barker\Domains\Agent\Support\DiscoveryBudget;
use RefactorCircus\Barker\Domains\Agent\Support\ProfileCache;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * The platform profile a request names, in this order:
 *
 * 1. the registry: an untrusted profile under `allowlist` answers 403
 *    `profile_not_trusted`;
 * 2. the cache, unless a refresh is forced;
 * 3. with `agent.async_discovery` on, an uncached profile is fetched on the
 *    queue (`ResolveProfileJob`) and the request answers 503
 *    `discovery_pending` with `Retry-After: 2`;
 * 4. the budget: a URI in failure backoff, or (for profiles not
 *    pre-approved) a spent global rate, answers 503 `discovery_throttled`;
 * 5. the fetch; a failure starts or doubles the URI's backoff, a success
 *    clears it and caches the profile.
 *
 * A read action: no events, no transaction.
 */
final class ResolvePlatformAction extends Action
{
    public const int ASYNC_RETRY_AFTER = 2;

    public function __construct(
        private readonly PlatformRegistry $registry,
        private readonly ProfileCache $cache,
        private readonly DiscoveryBudget $budget,
        private readonly ProfileFetcher $fetcher,
        private readonly Repository $config,
    ) {}

    /**
     * @throws ProtocolErrorException
     */
    protected function handle(ResolvePlatformData $data): PlatformProfile
    {
        PlatformResolvingActionEvent::dispatch($data);

        try {
            $response = $this->resolve($data);
        } catch (Throwable $exception) {
            PlatformResolvingFailedActionEvent::dispatch($exception, $data);

            throw $exception;
        }

        PlatformResolvedActionEvent::dispatch($data, $response);

        return $response;
    }

    /**
     * @throws ProtocolErrorException
     */
    private function resolve(ResolvePlatformData $data): PlatformProfile
    {
        $uri = $data->profile;

        if (! $this->registry->allows($uri)) {
            throw ProtocolErrorException::profileNotTrusted();
        }

        if (! $data->refresh && ($cached = $this->cache->get($uri)) !== null) {
            return $cached;
        }

        $this->budget->assertNotBackingOff($uri);

        if (! $data->synchronous && $this->asyncDiscovery()) {
            ResolveProfileJob::dispatch($uri);

            $content = __('barker::agent.discovery_pending');

            throw ProtocolErrorException::unavailable('discovery_pending', self::ASYNC_RETRY_AFTER, is_string($content) ? $content : null);
        }

        if (! $this->registry->isTrusted($uri)) {
            $this->budget->consume();
        }

        try {
            $profile = $this->fetcher->fetch($uri);
        } catch (ProtocolErrorException $exception) {
            if (in_array($exception->ucpCode, ['profile_unreachable', 'profile_malformed'], true)) {
                $this->budget->recordFailure($uri);
            }

            throw $exception;
        }

        $this->budget->recordSuccess($uri);
        $this->cache->put($profile);

        return $profile;
    }

    private function asyncDiscovery(): bool
    {
        $value = $this->config->get('barker.agent.async_discovery', false);

        return is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);
    }
}
