<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use RefactorCircus\Barker\Domains\Agent\Actions\NegotiateCapabilitiesAction;
use RefactorCircus\Barker\Domains\Agent\Data\NegotiateCapabilitiesData;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Events\CapabilitiesNegotiatedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\CapabilitiesNegotiatingActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\CapabilitiesNegotiatingFailedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;

function negotiationWith(string $version): NegotiateCapabilitiesData
{
    return new NegotiateCapabilitiesData(
        new PlatformProfile('https://platform.example/profile.json', $version, [], [], 60, new DateTimeImmutable),
        Operation::SearchCatalog,
    );
}

it('fires a starting and a finished event when an action succeeds', function (): void {
    Event::fake();
    $data = negotiationWith(Protocol::VERSION);

    $negotiated = app(NegotiateCapabilitiesAction::class)->execute($data);

    Event::assertDispatched(CapabilitiesNegotiatingActionEvent::class, fn (CapabilitiesNegotiatingActionEvent $event): bool => $event->data === $data);
    Event::assertDispatched(CapabilitiesNegotiatedActionEvent::class, fn (CapabilitiesNegotiatedActionEvent $event): bool => $event->negotiated === $negotiated);
    Event::assertNotDispatched(CapabilitiesNegotiatingFailedActionEvent::class);
});

it('fires a failed event when an action throws, and lets the exception through', function (): void {
    Event::fake();
    $data = negotiationWith('2020-01-01');

    expect(fn (): mixed => app(NegotiateCapabilitiesAction::class)->execute($data))->toThrow(ProtocolErrorException::class);

    Event::assertDispatched(
        CapabilitiesNegotiatingFailedActionEvent::class,
        fn (CapabilitiesNegotiatingFailedActionEvent $event): bool => $event->data === $data && $event->exception instanceof ProtocolErrorException,
    );
    Event::assertNotDispatched(CapabilitiesNegotiatedActionEvent::class);
});
