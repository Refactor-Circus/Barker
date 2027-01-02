<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Actions;

use Illuminate\Support\Str;
use RefactorCircus\Barker\Domains\Agent\Contracts\PlatformRegistry;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Barker\Domains\Agent\Events\PlatformFetchedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\PlatformFetchingActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\PlatformFetchingFailedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Support\DiscoveryBudget;
use RefactorCircus\Barker\Domains\Agent\Support\ProfileCache;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * Fetches an agent platform's profile from its own address and caches it, in
 * place of any cached one. `ResolvePlatformAction` decides when that is due.
 *
 * Unlike a resolve, which a cached profile answers, a fetch changes what
 * Barker knows about a platform, so Keen records it. The cache, the discovery
 * budget and the backoff keep it rare.
 */
final class FetchPlatformAction extends Action
{
    public function __construct(
        private readonly PlatformRegistry $registry,
        private readonly ProfileCache $cache,
        private readonly DiscoveryBudget $budget,
        private readonly ProfileFetcher $fetcher,
    ) {}

    /**
     * @throws ProtocolErrorException
     */
    protected function handle(ResolvePlatformData $data): PlatformProfile
    {
        PlatformFetchingActionEvent::dispatch($data);

        try {
            $platform = $this->fetch($data->profile);
        } catch (Throwable $exception) {
            PlatformFetchingFailedActionEvent::dispatch($exception, $data);

            throw $exception;
        }

        PlatformFetchedActionEvent::dispatch($platform, Str::before($platform->uri, '?'), $platform->version);

        return $platform;
    }

    /**
     * @throws ProtocolErrorException
     */
    private function fetch(string $uri): PlatformProfile
    {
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
}
