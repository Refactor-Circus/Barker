<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RefactorCircus\Barker\Domains\Agent\Actions\ResolvePlatformAction;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * Asynchronous discovery (`agent.async_discovery`): fetch an unknown
 * platform profile off the request, so the platform's retry finds it
 * cached. A failure is already recorded for backoff, so the job does not
 * retry it.
 */
final class ResolveProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 30;

    public function __construct(public readonly string $profile) {}

    public function uniqueId(): string
    {
        return hash('sha256', $this->profile);
    }

    public function handle(ResolvePlatformAction $action): void
    {
        try {
            $action->execute(new ResolvePlatformData($this->profile, synchronous: true));
        } catch (ProtocolErrorException) {
            // Recorded for backoff by the action; the platform's retry sees it.
        }
    }
}
