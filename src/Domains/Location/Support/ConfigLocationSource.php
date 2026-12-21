<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Log;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;

/**
 * The default `LocationSource`: the locations in `barker.locations.list`.
 *
 * Each entry is checked against the UCP location rules. One that breaks
 * them (no `id` or `name`, an amenity key that is not reverse-DNS or has no
 * `description`, hours without a valid IANA `timezone`, a time that is not
 * `HH:MM`, `opens` equal to `closes`, a repeated `id`) is dropped with one
 * warning naming its index, so bad config never breaks boot or discovery.
 *
 * Config is read on every call; the parsed list is kept only while the
 * config value stays the same, so a long-running worker warns once per
 * change. It cannot evaluate items or service targets: `canProvide()` and
 * `serves()` answer false.
 */
final class ConfigLocationSource implements LocationSource
{
    public const string AMENITY_PATTERN = '/^[a-z](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9_-]*[a-z0-9_])?)+$/';

    private const string TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    private const array DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const array ADDRESS_KEYS = ['extended_address', 'street_address', 'address_locality', 'address_region', 'address_country', 'postal_code'];

    private mixed $parsedFrom = null;

    /**
     * @var list<Location>|null
     */
    private ?array $locations = null;

    public function __construct(private readonly Repository $config) {}

    public function all(): array
    {
        $list = $this->config->get('barker.locations.list', []);

        if ($this->locations === null || $list !== $this->parsedFrom) {
            $this->parsedFrom = $list;
            $this->locations = $this->parse($list);
        }

        return $this->locations;
    }

    public function find(array $ids): array
    {
        $wanted = array_flip($ids);
        $found = [];

        foreach ($this->all() as $location) {
            if (isset($wanted[$location->id])) {
                $found[$location->id] = $location;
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

    /**
     * @return list<Location>
     */
    private function parse(mixed $list): array
    {
        if (! is_array($list)) {
            Log::warning('Barker ignored barker.locations.list: it is not a list of locations.');

            return [];
        }

        $locations = [];
        $seen = [];

        foreach ($list as $index => $entry) {
            $problem = is_array($entry) ? null : 'it is not an object';
            $location = $problem === null ? $this->location($entry, $problem) : null;

            if ($location !== null && isset($seen[$location->id])) {
                [$location, $problem] = [null, 'its id repeats an earlier entry'];
            }

            if ($location === null) {
                Log::warning(sprintf('Barker dropped barker.locations.list[%s]: %s.', $index, $problem ?? 'it is invalid'), ['index' => $index]);

                continue;
            }

            $seen[$location->id] = true;
            $locations[] = $location;
        }

        return $locations;
    }

    /**
     * The entry as a location, or null with the reason in `$problem`.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private function location(array $entry, ?string &$problem): ?Location
    {
        $id = $entry['id'] ?? null;
        $name = $entry['name'] ?? null;

        if (! (is_string($id) || is_int($id)) || (string) $id === '') {
            $problem = 'it has no id';

            return null;
        }

        if (! is_string($name) || trim($name) === '') {
            $problem = 'it has no name';

            return null;
        }

        $timezone = $entry['timezone'] ?? null;

        if ($timezone !== null && ! $this->isTimezone($timezone)) {
            $problem = 'its timezone is not an IANA time zone';

            return null;
        }

        /** @var string|null $timezone */
        $address = $this->address($entry['address'] ?? null, $problem);
        $geo = $problem === null ? $this->geo($entry['geo'] ?? null, $problem) : null;
        $amenities = $problem === null ? $this->amenities($entry['amenities'] ?? null, $problem) : null;
        $hours = $problem === null ? $this->hours($entry['hours'] ?? null, $problem) : null;
        $exceptions = $problem === null ? $this->exceptionHours($entry['exception_hours'] ?? null, $problem) : null;

        if ($problem === null && ($hours !== null || $exceptions !== null) && $timezone === null) {
            $problem = 'it has hours but no timezone';
        }

        if ($problem !== null) {
            return null;
        }

        return new Location((string) $id, $name, $address, $geo, $amenities, $hours, $exceptions, $timezone);
    }

    /**
     * @return array<string, string>|null
     */
    private function address(mixed $address, ?string &$problem): ?array
    {
        if ($address === null) {
            return null;
        }

        if (! is_array($address)) {
            $problem = 'its address is not an object';

            return null;
        }

        $members = [];

        foreach ($address as $key => $value) {
            if (! in_array($key, self::ADDRESS_KEYS, true) || ! is_string($value)) {
                $problem = sprintf('its address member [%s] is not a postal address string', $key);

                return null;
            }

            $members[$key] = $value;
        }

        return $members === [] ? null : $members;
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private function geo(mixed $geo, ?string &$problem): ?array
    {
        if ($geo === null) {
            return null;
        }

        $latitude = is_array($geo) ? ($geo['latitude'] ?? null) : null;
        $longitude = is_array($geo) ? ($geo['longitude'] ?? null) : null;

        if (! is_int($latitude) && ! is_float($latitude) || ! is_int($longitude) && ! is_float($longitude)
            || abs($latitude) > 90 || abs($longitude) > 180) {
            $problem = 'its geo needs a latitude (-90..90) and a longitude (-180..180)';

            return null;
        }

        return ['latitude' => (float) $latitude, 'longitude' => (float) $longitude];
    }

    /**
     * @return array<string, array{description: string}>|null
     */
    private function amenities(mixed $amenities, ?string &$problem): ?array
    {
        if ($amenities === null) {
            return null;
        }

        if (! is_array($amenities)) {
            $problem = 'its amenities are not an object';

            return null;
        }

        $valid = [];

        foreach ($amenities as $key => $amenity) {
            if (! is_string($key) || preg_match(self::AMENITY_PATTERN, $key) !== 1) {
                $problem = sprintf('its amenity key [%s] is not a reverse-DNS name', $key);

                return null;
            }

            $description = is_array($amenity) ? ($amenity['description'] ?? null) : null;

            if (! is_string($description) || trim($description) === '') {
                $problem = sprintf('its amenity [%s] has no description', $key);

                return null;
            }

            $valid[$key] = ['description' => $description];
        }

        return $valid === [] ? null : $valid;
    }

    /**
     * @return list<array{day: string, opens: string, closes: string}>|null
     */
    private function hours(mixed $hours, ?string &$problem): ?array
    {
        if ($hours === null) {
            return null;
        }

        if (! is_array($hours) || ! array_is_list($hours)) {
            $problem = 'its hours are not a list';

            return null;
        }

        $valid = [];

        foreach ($hours as $position => $hour) {
            $day = is_array($hour) ? ($hour['day'] ?? null) : null;

            if (! in_array($day, self::DAYS, true)) {
                $problem = sprintf('its hours[%d] has no valid day', $position);

                return null;
            }

            /** @var array<array-key, mixed> $hour */
            $interval = $this->interval($hour);

            if ($interval === null) {
                $problem = sprintf('its hours[%d] needs distinct HH:MM opens and closes', $position);

                return null;
            }

            $valid[] = ['day' => $day, ...$interval];
        }

        return $valid;
    }

    /**
     * @return list<array{valid_from: string, valid_through: string, title?: string, opens?: string, closes?: string}>|null
     */
    private function exceptionHours(mixed $exceptions, ?string &$problem): ?array
    {
        if ($exceptions === null) {
            return null;
        }

        if (! is_array($exceptions) || ! array_is_list($exceptions)) {
            $problem = 'its exception_hours are not a list';

            return null;
        }

        $valid = [];

        foreach ($exceptions as $position => $exception) {
            $from = is_array($exception) ? ($exception['valid_from'] ?? null) : null;
            $through = is_array($exception) ? ($exception['valid_through'] ?? null) : null;

            if (! $this->isDate($from) || ! $this->isDate($through) || $from > $through) {
                $problem = sprintf('its exception_hours[%d] needs valid_from on or before valid_through (YYYY-MM-DD)', $position);

                return null;
            }

            /** @var array<array-key, mixed> $exception */
            /** @var string $from */
            /** @var string $through */
            $entry = ['valid_from' => $from, 'valid_through' => $through];
            $title = $exception['title'] ?? null;

            if ($title !== null && ! is_string($title)) {
                $problem = sprintf('its exception_hours[%d] title is not a string', $position);

                return null;
            }

            if (is_string($title)) {
                $entry['title'] = $title;
            }

            $closure = ! array_key_exists('opens', $exception) && ! array_key_exists('closes', $exception);
            $interval = $closure ? [] : $this->interval($exception);

            if ($interval === null) {
                $problem = sprintf('its exception_hours[%d] needs distinct HH:MM opens and closes, or neither', $position);

                return null;
            }

            $valid[] = [...$entry, ...$interval];
        }

        return $valid;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return array{opens: string, closes: string}|null
     */
    private function interval(array $entry): ?array
    {
        $opens = $entry['opens'] ?? null;
        $closes = $entry['closes'] ?? null;

        if (! is_string($opens) || ! is_string($closes)
            || preg_match(self::TIME_PATTERN, $opens) !== 1 || preg_match(self::TIME_PATTERN, $closes) !== 1
            || $opens === $closes) {
            return null;
        }

        return ['opens' => $opens, 'closes' => $closes];
    }

    private function isDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function isTimezone(mixed $timezone): bool
    {
        return is_string($timezone) && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }
}
