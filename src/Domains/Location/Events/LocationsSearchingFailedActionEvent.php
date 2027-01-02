<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Events;

use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Location\Data\SearchLocationsData;
use RefactorCircus\Keystone\Contracts\ActionFailedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;
use RefactorCircus\Keystone\Events\DispatchesFailure;
use Throwable;

/**
 * `SearchLocationsAction` threw after it announced
 * `LocationsSearchingActionEvent`. Carries what that event does, plus the
 * exception, which still reaches the caller.
 */
final class LocationsSearchingFailedActionEvent implements ActionFailedEvent, ReadActionEvent
{
    use DispatchesFailure;
    use SerializesModels;

    public function __construct(
        public Throwable $exception,
        public SearchLocationsData $data,
    ) {}
}
