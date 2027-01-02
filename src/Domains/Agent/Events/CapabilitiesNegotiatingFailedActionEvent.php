<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Events;

use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Agent\Data\NegotiateCapabilitiesData;
use RefactorCircus\Keystone\Contracts\ActionFailedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;
use RefactorCircus\Keystone\Events\DispatchesFailure;
use Throwable;

/**
 * `NegotiateCapabilitiesAction` threw after it announced
 * `CapabilitiesNegotiatingActionEvent`. Carries what that event does, plus the
 * exception, which still reaches the caller.
 */
final class CapabilitiesNegotiatingFailedActionEvent implements ActionFailedEvent, ReadActionEvent
{
    use DispatchesFailure;
    use SerializesModels;

    public function __construct(
        public Throwable $exception,
        public NegotiateCapabilitiesData $data,
    ) {}
}
