<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Contracts;

use RefactorCircus\Barker\Domains\Location\Data\Location;

/**
 * Where the locations Barker serves come from. The default reads
 * `barker.locations.list` (`ConfigLocationSource`); bind your own to read
 * them from a database or another service.
 *
 * Only buyer-accessible locations belong here: internal sites (dark
 * kitchens, fulfilment-only hubs) must never be returned.
 */
interface LocationSource
{
    /**
     * Every location, in the source's own order. Discovery advertises the
     * location capabilities only while this is non-empty.
     *
     * @return list<Location>
     */
    public function all(): array;

    /**
     * The locations the given identifiers resolve to, keyed by the
     * identifier exactly as given (canonical ids, and any aliases the
     * source supports), in the source's own order. Identifiers that do not
     * resolve are left out.
     *
     * @param  list<string>  $ids
     * @return array<string, Location>
     */
    public function find(array $ids): array;

    /**
     * Whether every referenced item can currently be provided at the
     * location. An unknown or unevaluable item answers false.
     *
     * @param  list<string>  $items
     */
    public function canProvide(Location $location, array $items): bool;

    /**
     * Whether the location can provisionally serve the target: one entry,
     * `['point' => ['latitude' => …, 'longitude' => …]]` or
     * `['address' => ['address_country' => …, 'address_region' => …, 'postal_code' => …]]`.
     * A target the source cannot evaluate answers false.
     *
     * @param  array<string, mixed>  $target
     */
    public function serves(Location $location, array $target): bool;
}
