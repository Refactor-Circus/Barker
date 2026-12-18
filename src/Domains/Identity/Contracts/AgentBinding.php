<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Contracts;

use RefactorCircus\Barker\Domains\Identity\Data\Identity;

/**
 * Whether a token's OAuth client may act for the platform profile named
 * in `UCP-Agent` (D-B9). Asked when a token was accepted and no request
 * signature was verified; false answers 403 `profile_not_trusted`.
 */
interface AgentBinding
{
    public function allows(Identity $identity, string $profileUri): bool;
}
