<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\LocationServiceProvider;

/**
 * The location entries a profile advertises.
 *
 * @return list<string>
 */
function advertisedLocationEntries(TestResponse $response): array
{
    $capabilities = array_keys($response->json('ucp.capabilities') ?? []);

    return array_values(array_filter($capabilities, fn (string $name): bool => str_starts_with($name, 'dev.ucp.common.location.')));
}

/**
 * @param  list<Location>|null  $locations  null makes `all()` throw
 */
function bindLocationList(?array $locations): void
{
    app()->instance(LocationSource::class, new readonly class($locations) implements LocationSource
    {
        /**
         * @param  list<Location>|null  $locations
         */
        public function __construct(private ?array $locations) {}

        public function all(): array
        {
            return $this->locations ?? throw new RuntimeException('The store directory is down.');
        }

        public function find(array $ids): array
        {
            return [];
        }

        public function canProvide(Location $location, array $items): bool
        {
            return false;
        }

        public function serves(Location $location, array $target): bool
        {
            return false;
        }
    });
}

it('advertises locations while the source has one, whatever the config list holds', function () {
    config(['barker.locations.list' => []]);
    bindLocationList([new Location('host-1', 'Host store')]);

    expect(advertisedLocationEntries(test()->get('/.well-known/ucp')->assertOk()))
        ->toBe(['dev.ucp.common.location.search', 'dev.ucp.common.location.lookup']);
});

it('drops the location capabilities when the source is empty or fails', function (?array $locations) {
    config(['barker.locations.list' => [['id' => 'cfg', 'name' => 'Config store']]]);
    bindLocationList($locations);

    expect(advertisedLocationEntries(test()->get('/.well-known/ucp')->assertOk()))->toBe([]);
})->with([
    'empty' => [[]],
    'throws' => [null],
]);

it('keeps serving the profile when every configured entry is malformed', function () {
    Log::spy();
    config(['barker.locations.list' => [['name' => 'No id'], ['id' => 'x', 'name' => 'Bad', 'hours' => [['day' => 'monday', 'opens' => '09:00', 'closes' => '17:00']]]]]);

    $response = test()->get('/.well-known/ucp')->assertOk();

    expect(advertisedLocationEntries($response))->toBe([])
        ->and($response)->toMatchUcpSchema('profile.json#/$defs/business_schema');
    Log::shouldHaveReceived('warning')->twice();
});

it('registers the routes only while locations are enabled', function (bool $enabled) {
    config(['barker.locations.enabled' => $enabled]);
    app(Router::class)->setRoutes(new RouteCollection);

    (new LocationServiceProvider(app()))->boot();
    app(Router::class)->getRoutes()->refreshNameLookups();

    expect(app(Router::class)->getRoutes()->getByName('barker.locations.search') !== null)->toBe($enabled)
        ->and(app(Router::class)->getRoutes()->getByName('barker.locations.lookup') !== null)->toBe($enabled);
})->with([true, false]);
