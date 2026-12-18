<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use RefactorCircus\Barker\Domains\Location\Data\Location;

/**
 * Whether a location is open at an instant, under the UCP operating-hours
 * rules:
 *
 * - the instant is converted to the location's local date and time in its
 *   `timezone`;
 * - an interval is open at `opens` and closed at `closes`; `closes` before
 *   `opens` carries into the next local date, and the exact `00:00`–`23:59`
 *   pair is the whole date;
 * - several intervals on one day are split shifts;
 * - an `exception_hours` entry covering the local date replaces the regular
 *   schedule for it (no `opens`/`closes` means closed), and takes
 *   authority at local midnight over an interval carried from the day
 *   before;
 * - absent `hours` means the regular schedule is unknown.
 */
final class OpeningHours
{
    private const array DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * True when open, false when closed, null when the schedule cannot say
     * (no timezone, unknown regular hours, an unusable value). Only true
     * matches an hours filter.
     */
    public static function isOpenAt(Location $location, DateTimeInterface $instant): ?bool
    {
        if ($location->timezone === null) {
            return null;
        }

        try {
            $local = DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone($location->timezone));
        } catch (Exception) {
            return null;
        }

        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');
        $today = self::effectiveSchedule($location, $local);

        if ($today !== null && self::opensWithin($today, $minute)) {
            return true;
        }

        if (! self::hasException($location, $local->format('Y-m-d'))) {
            $yesterday = self::effectiveSchedule($location, $local->modify('-1 day'));

            if ($yesterday !== null && self::carriesInto($yesterday, $minute)) {
                return true;
            }

            if ($yesterday === null) {
                return null;
            }
        }

        return $today === null ? null : false;
    }

    /**
     * The intervals that begin on the local date: an exception's, else the
     * regular ones for its weekday; null when the regular schedule is
     * unknown.
     *
     * @return list<array{int, int}>|null [opens, closes] in minutes
     */
    private static function effectiveSchedule(Location $location, DateTimeImmutable $date): ?array
    {
        $day = $date->format('Y-m-d');
        $exceptions = array_filter(
            $location->exceptionHours ?? [],
            fn (array $exception): bool => $exception['valid_from'] <= $day && $day <= $exception['valid_through'],
        );

        if ($exceptions !== []) {
            $intervals = [];

            foreach ($exceptions as $exception) {
                if (isset($exception['opens'], $exception['closes'])) {
                    $intervals[] = self::interval($exception['opens'], $exception['closes']);
                }
            }

            return $intervals;
        }

        if ($location->hours === null) {
            return null;
        }

        $weekday = self::DAYS[(int) $date->format('N') - 1];
        $intervals = [];

        foreach ($location->hours as $hour) {
            if ($hour['day'] === $weekday) {
                $intervals[] = self::interval($hour['opens'], $hour['closes']);
            }
        }

        return $intervals;
    }

    private static function hasException(Location $location, string $day): bool
    {
        foreach ($location->exceptionHours ?? [] as $exception) {
            if ($exception['valid_from'] <= $day && $day <= $exception['valid_through']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an interval beginning today is open at the minute.
     *
     * @param  list<array{int, int}>  $intervals
     */
    private static function opensWithin(array $intervals, int $minute): bool
    {
        foreach ($intervals as [$opens, $closes]) {
            $open = match (true) {
                $opens === 0 && $closes === 23 * 60 + 59 => true,
                $closes > $opens => $opens <= $minute && $minute < $closes,
                default => $minute >= $opens,
            };

            if ($open) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an overnight interval from the day before is still open at the
     * minute.
     *
     * @param  list<array{int, int}>  $intervals
     */
    private static function carriesInto(array $intervals, int $minute): bool
    {
        foreach ($intervals as [$opens, $closes]) {
            if ($closes < $opens && $minute < $closes) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{int, int}
     */
    private static function interval(string $opens, string $closes): array
    {
        return [self::minutes($opens), self::minutes($closes)];
    }

    private static function minutes(string $time): int
    {
        [$hours, $minutes] = explode(':', $time, 2) + [1 => '0'];

        return (int) $hours * 60 + (int) $minutes;
    }
}
