<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use RefactorCircus\Barker\Domains\Agent\Actions\ResolvePlatformAction;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keen\Domains\Audit\Models\AuditEntryModel;

function resolveAudited(string $uri = AGENT_TEST_PROFILE): void
{
    app(ResolvePlatformAction::class)->execute(new ResolvePlatformData($uri));
}

it('records a platform profile when it is fetched, not when the cache answers', function (): void {
    fakePlatform();

    resolveAudited();
    resolveAudited();

    $entries = AuditEntryModel::query()->where('source', 'barker')->get();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe('platform.fetched')
        ->and($entries[0]->context)->toHaveKey('profile', AGENT_TEST_PROFILE)->toHaveKey('version');
});

it('records a failed fetch only while keen records failures', function (bool $failures): void {
    config()->set('keen.failures', $failures);
    fakePlatform();
    Http::fake(['*' => Http::response('', 500)]);

    expect(fn () => resolveAudited('https://unreachable.invalid/ucp'))->toThrow(ProtocolErrorException::class);

    expect(AuditEntryModel::query()->where('action', 'platform.fetching_failed')->count())->toBe($failures ? 1 : 0);
})->with([true, false]);

it('records nothing while its audit is off', function (): void {
    config()->set('barker.audit.enabled', false);
    fakePlatform();

    resolveAudited();

    expect(AuditEntryModel::query()->where('source', 'barker')->count())->toBe(0);
});
