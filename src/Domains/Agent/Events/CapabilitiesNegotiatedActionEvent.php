<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Agent\Data\NegotiateCapabilitiesData;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Keystone\Contracts\ActionFinishedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * Capabilities were negotiated with an agent platform.
 */
final class CapabilitiesNegotiatedActionEvent implements ActionFinishedEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public NegotiateCapabilitiesData $data,
        public Negotiated $negotiated,
    ) {}
}
