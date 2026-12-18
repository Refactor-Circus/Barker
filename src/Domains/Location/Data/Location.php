<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Data;

/**
 * One physical location in the UCP `location.json` shape. Schedule values
 * (`hours`, `exception_hours`) are local civil values in `timezone`, which
 * is set whenever either schedule is.
 *
 * Immutable; `ConfigLocationSource` builds it from validated config, and a
 * host source builds it with named arguments.
 */
final readonly class Location
{
    /**
     * @param  array<string, string>|null  $address  postal address members (`street_address`, `address_locality`, `address_region`, `address_country`, `postal_code`, …)
     * @param  array{latitude: float, longitude: float}|null  $geo
     * @param  array<string, array{description: string}>|null  $amenities  reverse-DNS key => presentation
     * @param  list<array{day: string, opens: string, closes: string}>|null  $hours
     * @param  list<array{valid_from: string, valid_through: string, title?: string, opens?: string, closes?: string}>|null  $exceptionHours
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?array $address = null,
        public ?array $geo = null,
        public ?array $amenities = null,
        public ?array $hours = null,
        public ?array $exceptionHours = null,
        public ?string $timezone = null,
    ) {}

    /**
     * The wire shape, with absent members left out.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $location = ['id' => $this->id, 'name' => $this->name];

        if ($this->address !== null) {
            $location['address'] = $this->address;
        }

        if ($this->geo !== null) {
            $location['geo'] = $this->geo;
        }

        if ($this->amenities !== null) {
            $location['amenities'] = $this->amenities;
        }

        if ($this->hours !== null) {
            $location['hours'] = $this->hours;
        }

        if ($this->exceptionHours !== null) {
            $location['exception_hours'] = $this->exceptionHours;
        }

        if ($this->timezone !== null) {
            $location['timezone'] = $this->timezone;
        }

        return $location;
    }
}
