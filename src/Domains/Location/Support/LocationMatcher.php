<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Support;

use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\Data\LocationCriteria;

/**
 * Applies search and lookup criteria to one location, all with AND:
 *
 * - `distance`: haversine from the centre, inclusive; no `geo`, no match;
 * - `filters.amenities`: every key present;
 * - `filters.hours.open_at`: open at the instant in the location's
 *   timezone; unknown hours never match;
 * - `serves` and `filters.items`: the `LocationSource` decides.
 */
final readonly class LocationMatcher
{
    public function __construct(private LocationSource $source) {}

    public function matches(Location $location, LocationCriteria $criteria): bool
    {
        return $this->withinDistance($location, $criteria)
            && $this->hasAmenities($location, $criteria)
            && ($criteria->openAt === null || OpeningHours::isOpenAt($location, $criteria->openAt) === true)
            && ($criteria->serves === null || $this->source->serves($location, $criteria->serves))
            && ($criteria->items === null || $this->source->canProvide($location, $criteria->items));
    }

    /**
     * Whether the query text names the location: its id, name, locality or
     * region contains it, ignoring case.
     */
    public function matchesQuery(Location $location, ?string $query): bool
    {
        $query = trim((string) $query);

        if ($query === '') {
            return true;
        }

        $haystacks = [$location->id, $location->name, $location->address['address_locality'] ?? '', $location->address['address_region'] ?? ''];

        foreach ($haystacks as $haystack) {
            if (mb_stripos($haystack, $query) !== false) {
                return true;
            }
        }

        return false;
    }

    private function withinDistance(Location $location, LocationCriteria $criteria): bool
    {
        if ($criteria->center === null || $criteria->maxDistance === null) {
            return true;
        }

        if ($location->geo === null) {
            return false;
        }

        $distance = Haversine::distance(
            $criteria->center['latitude'],
            $criteria->center['longitude'],
            $location->geo['latitude'],
            $location->geo['longitude'],
        );

        return $distance <= $criteria->maxDistance;
    }

    private function hasAmenities(Location $location, LocationCriteria $criteria): bool
    {
        foreach ($criteria->amenities ?? [] as $amenity) {
            if (! isset($location->amenities[$amenity])) {
                return false;
            }
        }

        return true;
    }
}
