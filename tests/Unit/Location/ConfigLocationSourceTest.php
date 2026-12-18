<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\Support\ConfigLocationSource;

function configSource(): ConfigLocationSource
{
    $source = app(LocationSource::class);

    return $source instanceof ConfigLocationSource ? $source : throw new RuntimeException('Not the config source.');
}

it('is the default location source, as a singleton', function () {
    expect(app(LocationSource::class))->toBeInstanceOf(ConfigLocationSource::class)
        ->and(app(LocationSource::class))->toBe(app(LocationSource::class));
});

it('reads locations.list into locations', function () {
    config(['barker.locations.list' => [[
        'id' => 'loc_1',
        'name' => 'Main store',
        'address' => ['address_locality' => 'Springfield', 'address_country' => 'US'],
        'geo' => ['latitude' => 40, 'longitude' => -74.5],
        'amenities' => ['dev.ucp.amenity.parking' => ['description' => 'Parking']],
        'hours' => [['day' => 'monday', 'opens' => '09:00', 'closes' => '17:00']],
        'exception_hours' => [['title' => 'Holiday', 'valid_from' => '2026-12-25', 'valid_through' => '2026-12-25']],
        'timezone' => 'America/New_York',
    ]]]);

    expect(configSource()->all())->toEqual([new Location(
        'loc_1',
        'Main store',
        ['address_locality' => 'Springfield', 'address_country' => 'US'],
        ['latitude' => 40.0, 'longitude' => -74.5],
        ['dev.ucp.amenity.parking' => ['description' => 'Parking']],
        [['day' => 'monday', 'opens' => '09:00', 'closes' => '17:00']],
        [['valid_from' => '2026-12-25', 'valid_through' => '2026-12-25', 'title' => 'Holiday']],
        'America/New_York',
    )]);
});

it('drops a malformed entry with one warning naming its index', function (mixed $entry, string $reason) {
    Log::spy();
    config(['barker.locations.list' => [['id' => 'good', 'name' => 'Good store'], $entry]]);

    expect(array_map(fn (Location $location): string => $location->id, configSource()->all()))->toBe(['good']);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context = []): bool => str_contains($message, 'barker.locations.list[1]')
            && str_contains($message, $reason) && $context === ['index' => 1],
    );
})->with([
    'not an object' => ['store', 'not an object'],
    'no id' => [['name' => 'Store'], 'no id'],
    'empty id' => [['id' => '', 'name' => 'Store'], 'no id'],
    'no name' => [['id' => 'x'], 'no name'],
    'amenity without description' => [['id' => 'x', 'name' => 'S', 'amenities' => ['dev.ucp.amenity.parking' => []]], 'no description'],
    'amenity with an empty description' => [['id' => 'x', 'name' => 'S', 'amenities' => ['dev.ucp.amenity.parking' => ['description' => ' ']]], 'no description'],
    'amenity key not reverse-DNS' => [['id' => 'x', 'name' => 'S', 'amenities' => ['parking' => ['description' => 'Parking']]], 'reverse-DNS'],
    'hours without timezone' => [['id' => 'x', 'name' => 'S', 'hours' => [['day' => 'monday', 'opens' => '09:00', 'closes' => '17:00']]], 'no timezone'],
    'exceptions without timezone' => [['id' => 'x', 'name' => 'S', 'exception_hours' => [['valid_from' => '2026-01-01', 'valid_through' => '2026-01-01']]], 'no timezone'],
    'not an IANA timezone' => [['id' => 'x', 'name' => 'S', 'timezone' => 'Mars/Olympus'], 'IANA'],
    'an offset is not a timezone' => [['id' => 'x', 'name' => 'S', 'timezone' => '+02:00'], 'IANA'],
    'time not HH:MM' => [['id' => 'x', 'name' => 'S', 'timezone' => 'UTC', 'hours' => [['day' => 'monday', 'opens' => '9:00', 'closes' => '17:00']]], 'HH:MM'],
    'opens equals closes' => [['id' => 'x', 'name' => 'S', 'timezone' => 'UTC', 'hours' => [['day' => 'monday', 'opens' => '00:00', 'closes' => '00:00']]], 'distinct'],
    'unknown day' => [['id' => 'x', 'name' => 'S', 'timezone' => 'UTC', 'hours' => [['day' => 'funday', 'opens' => '09:00', 'closes' => '17:00']]], 'day'],
    'exception dates reversed' => [['id' => 'x', 'name' => 'S', 'timezone' => 'UTC', 'exception_hours' => [['valid_from' => '2026-01-02', 'valid_through' => '2026-01-01']]], 'valid_from'],
    'exception with only opens' => [['id' => 'x', 'name' => 'S', 'timezone' => 'UTC', 'exception_hours' => [['valid_from' => '2026-01-01', 'valid_through' => '2026-01-01', 'opens' => '09:00']]], 'or neither'],
    'geo out of range' => [['id' => 'x', 'name' => 'S', 'geo' => ['latitude' => 91, 'longitude' => 0]], 'geo'],
    'address not strings' => [['id' => 'x', 'name' => 'S', 'address' => ['postal_code' => 12345]], 'address'],
    'repeated id' => [['id' => 'good', 'name' => 'Again'], 'repeats'],
]);

it('serves nothing and warns when locations.list is not a list', function () {
    Log::spy();
    config(['barker.locations.list' => 'not-json']);

    expect(configSource()->all())->toBe([]);

    Log::shouldHaveReceived('warning')->once();
});

it('parses a config value once, and again when it changes', function () {
    Log::spy();
    config(['barker.locations.list' => [['id' => 'x']]]);

    configSource()->all();
    configSource()->all();

    config(['barker.locations.list' => [['id' => 'y']]]);
    configSource()->all();

    Log::shouldHaveReceived('warning')->twice();
});

it('finds canonical ids in source order and cannot evaluate items or targets', function () {
    config(['barker.locations.list' => [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B'], ['id' => 'c', 'name' => 'C']]]);
    $source = configSource();

    expect(array_keys($source->find(['c', 'zzz', 'a'])))->toBe(['a', 'c'])
        ->and($source->canProvide($source->all()[0], ['sku-1']))->toBeFalse()
        ->and($source->serves($source->all()[0], ['point' => ['latitude' => 0, 'longitude' => 0]]))->toBeFalse();
});
