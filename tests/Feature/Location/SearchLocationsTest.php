<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\Support\Haversine;
use RefactorCircus\Barker\Protocol;

const LOCATION_SEARCH_RESPONSE = 'common/location_search.json#/$defs/search_response';

const LOCATION_ERROR_RESPONSE = 'common/types/error_response.json';

/**
 * Four stores: two in New York (one with unknown hours), an overnight
 * diner in Los Angeles and a kiosk without coordinates.
 *
 * @return list<array<string, mixed>>
 */
function locationFixtures(): array
{
    return [
        [
            'id' => 'loc_downtown',
            'name' => 'Downtown Store',
            'address' => ['street_address' => '100 Broadway', 'address_locality' => 'New York', 'address_region' => 'NY', 'address_country' => 'US', 'postal_code' => '10005'],
            'geo' => ['latitude' => 40.707, 'longitude' => -74.011],
            'amenities' => [
                'dev.ucp.amenity.parking' => ['description' => 'On-site parking'],
                'dev.ucp.amenity.shopping.curbside_pickup' => ['description' => 'Curbside pickup'],
            ],
            'timezone' => 'America/New_York',
            'hours' => [
                ['day' => 'monday', 'opens' => '09:00', 'closes' => '21:00'],
                ['day' => 'thursday', 'opens' => '09:00', 'closes' => '21:00'],
            ],
            'exception_hours' => [['title' => 'Thanksgiving', 'valid_from' => '2026-11-26', 'valid_through' => '2026-11-26']],
        ],
        [
            'id' => 'loc_uptown',
            'name' => 'Uptown Store',
            'address' => ['address_locality' => 'New York', 'address_region' => 'NY', 'address_country' => 'US'],
            'geo' => ['latitude' => 40.8, 'longitude' => -73.96],
            'amenities' => ['dev.ucp.amenity.parking' => ['description' => 'Parking']],
        ],
        [
            'id' => 'loc_diner',
            'name' => 'Night Owl Diner',
            'address' => ['address_locality' => 'Los Angeles', 'address_region' => 'CA', 'address_country' => 'US'],
            'geo' => ['latitude' => 34.05, 'longitude' => -118.25],
            'timezone' => 'America/Los_Angeles',
            'hours' => [['day' => 'sunday', 'opens' => '22:00', 'closes' => '02:00']],
        ],
        [
            'id' => 'loc_kiosk',
            'name' => 'Airport Kiosk',
            'amenities' => ['com.example.amenity.lockers' => ['description' => 'Parcel lockers']],
        ],
    ];
}

beforeEach(function () {
    fakePlatform();
    config(['barker.locations.list' => locationFixtures()]);
});

/**
 * @param  array<string, mixed>  $body
 */
function searchLocations(array $body = []): TestResponse
{
    return protocolPost(route('barker.locations.search'), $body, ucpHeaders());
}

/**
 * @return list<string>
 */
function locationIds(TestResponse $response): array
{
    return array_column($response->json('locations') ?? [], 'id');
}

/**
 * A source that serves and provides everything its predicates allow.
 */
function bindPermissiveLocationSource(bool $serves, bool $canProvide): void
{
    $config = app(LocationSource::class);

    app()->instance(LocationSource::class, new readonly class($config, $serves, $canProvide) implements LocationSource
    {
        public function __construct(private LocationSource $inner, private bool $servesAll, private bool $providesAll) {}

        public function all(): array
        {
            return $this->inner->all();
        }

        public function find(array $ids): array
        {
            return $this->inner->find($ids);
        }

        public function canProvide(Location $location, array $items): bool
        {
            return $this->providesAll && $location->id !== 'loc_uptown';
        }

        public function serves(Location $location, array $target): bool
        {
            return $this->servesAll && $location->id !== 'loc_diner';
        }
    });
}

it('registers both routes under the prefix with their operations', function () {
    $search = Route::getRoutes()->getByName('barker.locations.search');
    $lookup = Route::getRoutes()->getByName('barker.locations.lookup');

    expect($search?->uri())->toBe('ucp/locations/search')
        ->and($search?->methods())->toContain('POST')
        ->and($search?->defaults[Negotiate::OPERATION] ?? null)->toBe('search_locations')
        ->and($search?->gatherMiddleware())->toContain('barker.http', 'barker.negotiate')
        ->and($lookup?->uri())->toBe('ucp/locations/lookup')
        ->and($lookup?->defaults[Negotiate::OPERATION] ?? null)->toBe('lookup_locations');
});

it('browses every location in source order on an empty request', function () {
    $response = searchLocations()->assertOk()
        ->assertHeader('Cache-Control', 'no-cache, private');

    expect(locationIds($response))->toBe(['loc_downtown', 'loc_uptown', 'loc_diner', 'loc_kiosk'])
        ->and($response->json('ucp'))->toBe(['version' => Protocol::VERSION, 'capabilities' => ['dev.ucp.common.location.search' => [['version' => Protocol::VERSION]]]])
        ->and($response->json('pagination'))->toBe(['has_next_page' => false, 'total_count' => 4])
        ->and($response->json('locations.0'))->toEqual(locationFixtures()[0])
        ->and($response)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
});

it('matches the query against id, name, locality and region, ignoring case', function (string $query, array $ids) {
    $response = searchLocations(['query' => $query])->assertOk();

    expect(locationIds($response))->toBe($ids)
        ->and($response)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
})->with([
    'name' => ['night owl', ['loc_diner']],
    'id' => ['LOC_KIOSK', ['loc_kiosk']],
    'locality' => ['los angeles', ['loc_diner']],
    'region' => ['ny', ['loc_downtown', 'loc_uptown']],
    'nothing' => ['paris', []],
]);

it('keeps locations within the distance, inclusive, and never those without geo', function () {
    $center = ['latitude' => 40.75, 'longitude' => -74.0];
    $exact = Haversine::distance(40.75, -74.0, 40.8, -73.96);

    $atBoundary = searchLocations(['distance' => ['center' => $center, 'max' => $exact]])->assertOk();
    $inside = searchLocations(['distance' => ['center' => $center, 'max' => $exact - 0.001]])->assertOk();
    $everywhere = searchLocations(['distance' => ['center' => $center, 'max' => 1_000_000]])->assertOk();

    expect(locationIds($atBoundary))->toBe(['loc_downtown', 'loc_uptown'])
        ->and(locationIds($inside))->toBe(['loc_downtown'])
        ->and(locationIds($everywhere))->toBe(['loc_downtown', 'loc_uptown'])
        ->and($atBoundary)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
});

it('refuses a radius past limits.location_radius_m rather than clamp it', function () {
    config(['barker.limits.location_radius_m' => 50_000]);

    $response = searchLocations(['distance' => ['center' => ['latitude' => 40.75, 'longitude' => -74.0], 'max' => 50_001]])
        ->assertStatus(400);

    expect($response->json('messages.0'))->toMatchArray(['type' => 'error', 'code' => 'invalid_request', 'path' => '$.distance.max'])
        ->and($response)->toMatchUcpSchema(LOCATION_ERROR_RESPONSE);
});

it('needs a centre and a max with a distance', function (array $distance, string $path) {
    $response = searchLocations(['distance' => $distance])->assertStatus(400);

    expect(array_column($response->json('messages'), 'path'))->toContain($path)
        ->and($response)->toMatchUcpSchema(LOCATION_ERROR_RESPONSE);
})->with([
    'no max' => [['center' => ['latitude' => 1, 'longitude' => 2]], '$.distance'],
    'no center' => [['max' => 10], '$.distance'],
    'latitude out of range' => [['center' => ['latitude' => 91, 'longitude' => 2], 'max' => 10], '$.distance.center.latitude'],
    'negative max' => [['center' => ['latitude' => 1, 'longitude' => 2], 'max' => -1], '$.distance.max'],
]);

it('requires every requested amenity', function (array $amenities, array $ids) {
    $response = searchLocations(['filters' => ['amenities' => $amenities]])->assertOk();

    expect(locationIds($response))->toBe($ids)
        ->and($response)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
})->with([
    'one' => [['dev.ucp.amenity.parking'], ['loc_downtown', 'loc_uptown']],
    'all of two' => [['dev.ucp.amenity.parking', 'dev.ucp.amenity.shopping.curbside_pickup'], ['loc_downtown']],
    'custom' => [['com.example.amenity.lockers'], ['loc_kiosk']],
    'no prefix matching' => [['dev.ucp.amenity'], []],
]);

it('keeps only locations known to be open at the instant', function (string $openAt, array $ids) {
    $response = searchLocations(['filters' => ['hours' => ['open_at' => $openAt]]])->assertOk();

    expect(locationIds($response))->toBe($ids)
        ->and($response)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
})->with([
    // 2026-05-18 is a Monday. Uptown and the kiosk have no hours: never open.
    'Monday morning in New York, given in UTC' => ['2026-05-18T13:30:00Z', ['loc_downtown']],
    'Monday morning in New York, given in Tokyo' => ['2026-05-18T22:30:00+09:00', ['loc_downtown']],
    'Sunday night in Los Angeles is Monday in UTC' => ['2026-05-18T05:30:00Z', ['loc_diner']],
    'after midnight, carried from Sunday' => ['2026-05-18T01:30:00-07:00', ['loc_diner']],
    'Thanksgiving closure' => ['2026-11-26T15:00:00Z', []],
    'the Thursday after' => ['2026-12-03T15:00:00Z', ['loc_downtown']],
]);

it('refuses an open_at without an offset', function (string $openAt) {
    $response = searchLocations(['filters' => ['hours' => ['open_at' => $openAt]]])->assertStatus(400);

    expect($response->json('messages.0.path'))->toBe('$.filters.hours.open_at')
        ->and($response)->toMatchUcpSchema(LOCATION_ERROR_RESPONSE);
})->with(['2026-05-18T13:30:00', '2026-05-18', 'tomorrow', '2026-02-30T10:00:00Z']);

it('asks the source about items and serves, and the config source never matches', function (array $body) {
    $response = searchLocations($body)->assertOk();

    expect(locationIds($response))->toBe([])
        ->and($response)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
})->with([
    'items' => [['filters' => ['items' => ['sku-1']]]],
    'serves point' => [['serves' => ['point' => ['latitude' => 40.7, 'longitude' => -74.0]]]],
    'serves address' => [['serves' => ['address' => ['postal_code' => '10005']]]],
]);

it('combines a source that can answer items and serves with AND', function () {
    bindPermissiveLocationSource(serves: true, canProvide: true);

    $response = searchLocations([
        'serves' => ['address' => ['address_country' => 'US']],
        'filters' => ['items' => ['sku-1', 'sku-2']],
    ])->assertOk();

    expect(locationIds($response))->toBe(['loc_downtown', 'loc_kiosk'])
        ->and($response)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);
});

it('refuses a filter it does not support', function (string $filter) {
    $response = searchLocations(['filters' => [$filter => true]])->assertStatus(400);

    expect($response->json('messages.0'))->toMatchArray(['code' => 'invalid_request', 'severity' => 'recoverable', 'path' => '$.filters'])
        ->and($response->json('messages.0.content'))->toContain($filter)
        ->and($response)->toMatchUcpSchema(LOCATION_ERROR_RESPONSE);
})->with(['open_now', 'com.example.filter.rating']);

it('refuses a serves that is not exactly one supported target', function (array $serves, string $path) {
    $response = searchLocations(['serves' => $serves])->assertStatus(400);

    expect(array_column($response->json('messages'), 'path'))->toContain($path)
        ->and($response)->toMatchUcpSchema(LOCATION_ERROR_RESPONSE);
})->with([
    'empty' => [[], '$.serves'],
    'two targets' => [['point' => ['latitude' => 1, 'longitude' => 2], 'address' => ['postal_code' => '1']], '$.serves'],
    'an extension target' => [['com.example.zone' => ['id' => 'z1']], '$.serves'],
    'an empty address' => [['address' => []], '$.serves.address'],
    'blank address members' => [['address' => ['address_country' => '', 'postal_code' => ' ']], '$.serves.address'],
    'only unrecognised address members' => [['address' => ['street_address' => '1 Main St']], '$.serves.address'],
    'a point without longitude' => [['point' => ['latitude' => 1]], '$.serves.point'],
]);

it('pages with a signed cursor bound to the query', function () {
    $first = searchLocations(['pagination' => ['limit' => 3]])->assertOk();
    $cursor = $first->json('pagination.cursor');

    expect(locationIds($first))->toBe(['loc_downtown', 'loc_uptown', 'loc_diner'])
        ->and($first->json('pagination.has_next_page'))->toBeTrue()
        ->and($cursor)->toBeString()
        ->and($first)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);

    $second = searchLocations(['pagination' => ['limit' => 3, 'cursor' => $cursor]])->assertOk();

    expect(locationIds($second))->toBe(['loc_kiosk'])
        ->and($second->json('pagination'))->toBe(['has_next_page' => false, 'total_count' => 4])
        ->and($second)->toMatchUcpSchema(LOCATION_SEARCH_RESPONSE);

    $otherQuery = searchLocations(['query' => 'store', 'pagination' => ['cursor' => $cursor]])->assertStatus(400);
    $tampered = searchLocations(['pagination' => ['cursor' => $cursor.'x']])->assertStatus(400);

    expect($otherQuery->json('messages.0'))->toMatchArray(['code' => 'invalid_cursor', 'path' => '$.pagination.cursor'])
        ->and($tampered->json('messages.0.code'))->toBe('invalid_cursor')
        ->and($tampered)->toMatchUcpSchema(LOCATION_ERROR_RESPONSE);
});

it('caps the page size at limits.page_size_max and defaults to search.default_limit', function () {
    config(['barker.limits.page_size_max' => 2, 'barker.search.default_limit' => 1]);

    expect(locationIds(searchLocations(['pagination' => ['limit' => 10]])))->toBe(['loc_downtown', 'loc_uptown'])
        ->and(locationIds(searchLocations()))->toBe(['loc_downtown']);

    searchLocations(['pagination' => ['limit' => 0]])->assertStatus(400);
});
