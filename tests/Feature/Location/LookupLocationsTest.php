<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Protocol;

const LOCATION_LOOKUP_RESPONSE = 'common/location_lookup.json#/$defs/lookup_response';

beforeEach(function () {
    fakePlatform();
    config(['barker.locations.list' => [
        ['id' => 'loc_a', 'name' => 'Store A', 'geo' => ['latitude' => 10, 'longitude' => 10], 'amenities' => ['dev.ucp.amenity.parking' => ['description' => 'Parking']]],
        ['id' => 'loc_b', 'name' => 'Store B', 'geo' => ['latitude' => 50, 'longitude' => 50]],
        ['id' => 'loc_c', 'name' => 'Store C'],
    ]]);
});

/**
 * @param  array<string, mixed>  $body
 */
function lookupLocations(array $body): TestResponse
{
    return protocolPost(route('barker.locations.lookup'), $body, ucpHeaders());
}

it('returns resolved locations in source order with their inputs', function () {
    $response = lookupLocations(['ids' => ['loc_c', 'loc_a', 'loc_c']])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-cache, private');

    expect($response->json('locations'))->toBe([
        ['id' => 'loc_a', 'inputs' => [['id' => 'loc_a']], 'name' => 'Store A', 'geo' => ['latitude' => 10.0, 'longitude' => 10.0], 'amenities' => ['dev.ucp.amenity.parking' => ['description' => 'Parking']]],
        ['id' => 'loc_c', 'inputs' => [['id' => 'loc_c']], 'name' => 'Store C'],
    ])
        ->and($response->json('ucp.capabilities'))->toBe(['dev.ucp.common.location.lookup' => [['version' => Protocol::VERSION]]])
        ->and($response->json())->not->toHaveKey('messages')
        ->and($response)->toMatchUcpSchema(LOCATION_LOOKUP_RESPONSE);
});

it('echoes each id exactly and correlates aliases to one location', function () {
    $config = app(LocationSource::class);

    app()->instance(LocationSource::class, new readonly class($config) implements LocationSource
    {
        public function __construct(private LocationSource $inner) {}

        public function all(): array
        {
            return $this->inner->all();
        }

        public function find(array $ids): array
        {
            $found = [];

            foreach ($ids as $id) {
                $canonical = strtolower(trim($id));

                if ($this->inner->find([$canonical]) !== []) {
                    $found[$id] = $this->inner->find([$canonical])[$canonical];
                }
            }

            return $found;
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

    $response = lookupLocations(['ids' => ['loc_b', ' LOC_B ']])->assertOk();

    expect($response->json('locations.0.inputs'))->toBe([['id' => 'loc_b'], ['id' => ' LOC_B ']])
        ->and($response->json('locations'))->toHaveCount(1)
        ->and($response)->toMatchUcpSchema(LOCATION_LOOKUP_RESPONSE);
});

it('adds an info not_found for each id that does not resolve', function () {
    $response = lookupLocations(['ids' => ['loc_a', 'nope', 'gone', 'nope']])->assertOk();

    expect(array_column($response->json('locations'), 'id'))->toBe(['loc_a'])
        ->and($response->json('messages'))->toBe([
            ['type' => 'info', 'code' => 'not_found', 'content' => 'nope'],
            ['type' => 'info', 'code' => 'not_found', 'content' => 'gone'],
        ])
        ->and($response)->toMatchUcpSchema(LOCATION_LOOKUP_RESPONSE);
});

it('processes only the first limits.location_ids distinct ids', function () {
    config(['barker.limits.location_ids' => 2]);

    $response = lookupLocations(['ids' => ['loc_b', 'loc_b', 'loc_a', 'missing', 'loc_c']])->assertOk();

    expect(array_column($response->json('locations'), 'id'))->toBe(['loc_a', 'loc_b'])
        ->and($response->json('messages'))->toBe([[
            'type' => 'info',
            'code' => 'batch_limit_applied',
            'content' => 'Processed the first 2 of 4 distinct identifiers; 2 identifier(s) were not processed.',
        ]])
        ->and($response)->toMatchUcpSchema(LOCATION_LOOKUP_RESPONSE);
});

it('refines resolved locations with the search criteria, without a message', function (array $criteria, array $ids) {
    $response = lookupLocations(['ids' => ['loc_a', 'loc_b', 'loc_c'], ...$criteria])->assertOk();

    expect(array_column($response->json('locations'), 'id'))->toBe($ids)
        ->and($response->json())->not->toHaveKey('messages')
        ->and($response)->toMatchUcpSchema(LOCATION_LOOKUP_RESPONSE);
})->with([
    'distance' => [['distance' => ['center' => ['latitude' => 10, 'longitude' => 10], 'max' => 0]], ['loc_a']],
    'amenities' => [['filters' => ['amenities' => ['dev.ucp.amenity.parking']]], ['loc_a']],
    'unknown hours' => [['filters' => ['hours' => ['open_at' => '2026-05-18T12:00:00Z']]], []],
    'items' => [['filters' => ['items' => ['sku-1']]], []],
    'serves' => [['serves' => ['point' => ['latitude' => 10, 'longitude' => 10]]], []],
]);

it('refuses a lookup without ids or with an unsupported filter', function (array $body, string $path) {
    $response = lookupLocations($body)->assertStatus(400);

    expect(array_column($response->json('messages'), 'path'))->toContain($path)
        ->and($response)->toMatchUcpSchema('common/types/error_response.json');
})->with([
    'no ids' => [[], '$.ids'],
    'empty ids' => [['ids' => []], '$.ids'],
    'an id that is not a string' => [['ids' => [12]], '$.ids[0]'],
    'unknown filter' => [['ids' => ['loc_a'], 'filters' => ['rating' => 4]], '$.filters'],
    'two serves targets' => [['ids' => ['loc_a'], 'serves' => ['point' => ['latitude' => 1, 'longitude' => 1], 'address' => ['postal_code' => '1']]], '$.serves'],
]);
