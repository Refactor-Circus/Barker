<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Keystone\Contracts\ActionStartingEvent;

/**
 * An agent platform's profile is about to be fetched from its own address.
 */
final class PlatformFetchingActionEvent implements ActionStartingEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public ResolvePlatformData $data,
    ) {}
}
