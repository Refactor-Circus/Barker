<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\Support\OpeningHours;

/**
 * @param  list<array{day: string, opens: string, closes: string}>|null  $hours
 * @param  list<array{valid_from: string, valid_through: string, title?: string, opens?: string, closes?: string}>|null  $exceptions
 */
function scheduledLocation(?array $hours, ?array $exceptions = null, ?string $timezone = 'America/New_York'): Location
{
    return new Location('loc', 'Store', hours: $hours, exceptionHours: $exceptions, timezone: $timezone);
}

it('evaluates the instant in the location timezone', function (string $instant, bool $open) {
    $location = scheduledLocation([['day' => 'monday', 'opens' => '09:00', 'closes' => '17:00']]);

    expect(OpeningHours::isOpenAt($location, new DateTimeImmutable($instant)))->toBe($open);
})->with([
    // 2026-05-18 is a Monday; New York is UTC-4 in May.
    'opening minute, given in UTC' => ['2026-05-18T13:00:00Z', true],
    'a minute before opening' => ['2026-05-18T12:59:00Z', false],
    'same instant, another offset' => ['2026-05-18T22:30:00+09:30', true],
    'closing minute is closed' => ['2026-05-18T21:00:00Z', false],
    'Monday in UTC, Sunday in New York' => ['2026-05-18T02:00:00Z', false],
]);

it('combines split shifts on one day', function (string $time, bool $open) {
    $location = scheduledLocation([
        ['day' => 'tuesday', 'opens' => '09:00', 'closes' => '12:00'],
        ['day' => 'tuesday', 'opens' => '13:00', 'closes' => '21:00'],
    ]);

    expect(OpeningHours::isOpenAt($location, new DateTimeImmutable('2026-05-19T'.$time.'-04:00')))->toBe($open);
})->with([
    ['11:59:00', true],
    ['12:30:00', false],
    ['13:00:00', true],
]);

it('carries an overnight interval into the next day', function (string $instant, bool $open) {
    $location = scheduledLocation([['day' => 'friday', 'opens' => '22:00', 'closes' => '02:00']], timezone: 'America/Los_Angeles');

    expect(OpeningHours::isOpenAt($location, new DateTimeImmutable($instant)))->toBe($open);
})->with([
    'Friday night' => ['2026-05-22T23:30:00-07:00', true],
    'Saturday after midnight' => ['2026-05-23T01:59:00-07:00', true],
    'Saturday at closing' => ['2026-05-23T02:00:00-07:00', false],
    'Friday before opening' => ['2026-05-22T21:59:00-07:00', false],
]);

it('treats 00:00-23:59 as the whole day', function () {
    $location = scheduledLocation([['day' => 'saturday', 'opens' => '00:00', 'closes' => '23:59']]);

    expect(OpeningHours::isOpenAt($location, new DateTimeImmutable('2026-05-23T23:59:30-04:00')))->toBeTrue()
        ->and(OpeningHours::isOpenAt($location, new DateTimeImmutable('2026-05-23T00:00:00-04:00')))->toBeTrue()
        ->and(OpeningHours::isOpenAt($location, new DateTimeImmutable('2026-05-24T00:00:00-04:00')))->toBeFalse();
});

it('applies exception hours over the regular schedule within their dates', function (string $instant, bool $open) {
    $location = scheduledLocation(
        [
            ['day' => 'thursday', 'opens' => '09:00', 'closes' => '21:00'],
            ['day' => 'wednesday', 'opens' => '20:00', 'closes' => '03:00'],
        ],
        [
            ['title' => 'Thanksgiving', 'valid_from' => '2026-11-26', 'valid_through' => '2026-11-26'],
            ['valid_from' => '2026-12-24', 'valid_through' => '2026-12-26', 'opens' => '10:00', 'closes' => '14:00'],
        ],
    );

    expect(OpeningHours::isOpenAt($location, new DateTimeImmutable($instant)))->toBe($open);
})->with([
    'closure day' => ['2026-11-26T12:00:00-05:00', false],
    'overnight from Wednesday stops at the closure' => ['2026-11-26T01:00:00-05:00', false],
    'the Thursday after is regular' => ['2026-12-03T12:00:00-05:00', true],
    'holiday hours open' => ['2026-12-24T11:00:00-05:00', true],
    'holiday hours replace regular hours' => ['2026-12-24T16:00:00-05:00', false],
    'last holiday date' => ['2026-12-26T13:59:00-05:00', true],
]);

it('answers unknown without regular hours or a timezone', function () {
    $instant = new DateTimeImmutable('2026-05-18T15:00:00Z');

    expect(OpeningHours::isOpenAt(scheduledLocation(null), $instant))->toBeNull()
        ->and(OpeningHours::isOpenAt(scheduledLocation([['day' => 'monday', 'opens' => '09:00', 'closes' => '17:00']], timezone: null), $instant))->toBeNull()
        ->and(OpeningHours::isOpenAt(scheduledLocation(null, [['valid_from' => '2026-05-18', 'valid_through' => '2026-05-18', 'opens' => '10:00', 'closes' => '12:00']]), $instant))->toBeTrue()
        ->and(OpeningHours::isOpenAt(scheduledLocation(null, [['valid_from' => '2026-05-18', 'valid_through' => '2026-05-18']]), $instant))->toBeFalse();
});
