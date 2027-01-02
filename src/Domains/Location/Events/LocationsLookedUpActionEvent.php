<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Location\Data\LookupLocationsData;
use RefactorCircus\Keystone\Contracts\ActionFinishedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * A location lookup by id answered with this many locations.
 */
final class LocationsLookedUpActionEvent implements ActionFinishedEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public LookupLocationsData $data,
        public int $resultCount,
    ) {}
}
