<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Location\Data\SearchLocationsData;
use RefactorCircus\Keystone\Contracts\ActionFinishedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * A location search answered with this many locations on the page.
 */
final class LocationsSearchedActionEvent implements ActionFinishedEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public SearchLocationsData $data,
        public int $resultCount,
    ) {}
}
