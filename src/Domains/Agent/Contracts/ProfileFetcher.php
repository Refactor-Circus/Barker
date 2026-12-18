<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Contracts;

use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * Fetches and validates a platform profile. It never caches: the
 * `ProfileCache` and `DiscoveryBudget` sit in front of it.
 */
interface ProfileFetcher
{
    /**
     * @throws ProtocolErrorException `invalid_profile_url` (400), `profile_unreachable` (424) or `profile_malformed` (422)
     */
    public function fetch(string $uri): PlatformProfile;
}
