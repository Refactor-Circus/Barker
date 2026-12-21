<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Actions\NegotiateCapabilitiesAction;
use RefactorCircus\Barker\Domains\Agent\Data\NegotiateCapabilitiesData;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Support\BusinessCapabilities;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;

beforeEach(function (): void {
    config(['barker.locations.list' => [['id' => 'loc-1', 'name' => 'Main store']]]);
});

/**
 * @param  array<string, list<array<string, mixed>>>  $capabilities
 */
function negotiateWith(array $capabilities, Operation $operation = Operation::SearchCatalog, string $version = Protocol::VERSION): Negotiated
{
    $platform = new PlatformProfile(AGENT_TEST_PROFILE, $version, $capabilities, [], 300, new DateTimeImmutable);

    return app(NegotiateCapabilitiesAction::class)->execute(new NegotiateCapabilitiesData($platform, $operation));
}

it('maps each operation to its capability, scope and service', function (Operation $operation, string $capability, ?string $scope, string $service) {
    expect($operation->capability())->toBe($capability)
        ->and($operation->scope()?->value)->toBe($scope)
        ->and($operation->service())->toBe($service);
})->with([
    [Operation::SearchCatalog, 'dev.ucp.shopping.catalog.search', 'dev.ucp.shopping.catalog.search:read', 'dev.ucp.shopping'],
    [Operation::LookupCatalog, 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.shopping.catalog.lookup:read', 'dev.ucp.shopping'],
    [Operation::GetProduct, 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.shopping.catalog.lookup:read', 'dev.ucp.shopping'],
    [Operation::SearchLocations, 'dev.ucp.common.location.search', null, 'dev.ucp.common'],
    [Operation::LookupLocations, 'dev.ucp.common.location.lookup', null, 'dev.ucp.common'],
]);

it('lists the business capabilities of the enabled surfaces', function (array $config, array $names) {
    config($config);

    expect(array_keys(app(BusinessCapabilities::class)->all()))->toBe($names);
})->with([
    'all' => [[], ['dev.ucp.shopping.catalog.search', 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.common.location.search', 'dev.ucp.common.location.lookup', 'dev.ucp.common.identity_linking']],
    'catalog off' => [['barker.catalog.enabled' => false], ['dev.ucp.common.location.search', 'dev.ucp.common.location.lookup', 'dev.ucp.common.identity_linking']],
    'locations off' => [['barker.locations.enabled' => false], ['dev.ucp.shopping.catalog.search', 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.common.identity_linking']],
    'linking off' => [['barker.identity_linking.enabled' => false], ['dev.ucp.shopping.catalog.search', 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.common.location.search', 'dev.ucp.common.location.lookup']],
]);

it('gives each business capability its version, spec and schema', function () {
    expect(app(BusinessCapabilities::class)->all()['dev.ucp.shopping.catalog.search'])->toBe([[
        'version' => Protocol::VERSION,
        'spec' => Protocol::specUrl('shopping/catalog/search'),
        'schema' => Protocol::schemaUrl('shopping/catalog_search.json'),
    ]]);
});

it('refuses a platform on another protocol version, naming the supported one', function () {
    expect(fn () => negotiateWith(allPlatformCapabilities(), version: '2026-01-11'))->toThrow(function (ProtocolErrorException $exception) {
        expect($exception->ucpCode)->toBe('version_unsupported')
            ->and($exception->status)->toBe(422)
            ->and($exception->rpcCode)->toBe(-32001)
            ->and($exception->content())->toContain(Protocol::VERSION);
    });
});

it('negotiates the shared capabilities', function () {
    $negotiated = negotiateWith(allPlatformCapabilities());

    expect($negotiated->compatible())->toBeTrue()
        ->and($negotiated->capabilities)->toBe([
            'dev.ucp.shopping.catalog.search' => Protocol::VERSION,
            'dev.ucp.shopping.catalog.lookup' => Protocol::VERSION,
            'dev.ucp.common.location.search' => Protocol::VERSION,
            'dev.ucp.common.location.lookup' => Protocol::VERSION,
        ])
        ->and($negotiated->responseUcp())->toBe([
            'version' => Protocol::VERSION,
            'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]],
        ])
        ->and($negotiated->profileUri)->toBe(AGENT_TEST_PROFILE);
});

it('is incompatible when the operation capability is not shared', function (array $capabilities) {
    config(['barker.continue_urls.catalog' => 'https://shop.test/catalog']);

    $negotiated = negotiateWith($capabilities, Operation::LookupCatalog);

    expect($negotiated->compatible())->toBeFalse()
        ->and($negotiated->incompatibleBody())->toMatchUcpSchema('common/types/error_response.json')
        ->and(json_encode($negotiated->incompatibleBody()))->toBe(json_encode([
            'ucp' => ['version' => Protocol::VERSION, 'status' => 'error', 'capabilities' => (object) []],
            'messages' => [[
                'type' => 'error',
                'code' => 'capabilities_incompatible',
                'content' => __('barker::agent.capabilities_incompatible', ['capability' => 'dev.ucp.shopping.catalog.lookup']),
                'severity' => 'unrecoverable',
            ]],
            'continue_url' => 'https://shop.test/catalog',
        ]));
})->with([
    'missing' => [['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]],
    'other version' => [['dev.ucp.shopping.catalog.lookup' => [['version' => '2026-01-11']]]],
]);

it('continues at app.url without a catalog continue URL', function () {
    expect(negotiateWith([])->continueUrl)->toBe('https://shop.test');
});
