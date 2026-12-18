<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Contracts;

/**
 * Which platforms the business deals with: whether a profile may be used
 * at all, and whether it is pre-approved (skipping the discovery budget).
 */
interface PlatformRegistry
{
    /**
     * Whether a request from this profile may proceed; false answers 403
     * `profile_not_trusted`.
     */
    public function allows(string $profileUri): bool;

    /**
     * Whether the profile is pre-approved, so its fetches skip the global
     * discovery rate limit.
     */
    public function isTrusted(string $profileUri): bool;
}
