<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Keystone\Contracts\ActionFinishedEvent;

/**
 * An agent platform's profile was fetched from its own address and cached.
 * `$profile` is that address without its query string.
 */
final class PlatformFetchedActionEvent implements ActionFinishedEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public PlatformProfile $platform,
        public string $profile,
        public string $version,
    ) {}
}
