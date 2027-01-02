<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Events;

use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Keystone\Contracts\ActionFailedEvent;
use RefactorCircus\Keystone\Events\DispatchesFailure;
use Throwable;

/**
 * `FetchPlatformAction` threw after it announced
 * `PlatformFetchingActionEvent`. Carries what that event does, plus the
 * exception, which still reaches the caller.
 */
final class PlatformFetchingFailedActionEvent implements ActionFailedEvent
{
    use DispatchesFailure;
    use SerializesModels;

    public function __construct(
        public Throwable $exception,
        public ResolvePlatformData $data,
    ) {}
}
