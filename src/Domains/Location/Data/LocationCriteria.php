<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Data;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Location\Support\ConfigLocationSource;

/**
 * The structured constraints search and lookup share, combined with AND:
 * the `distance` radius, the `serves` target and the `filters`
 * (`amenities`, `hours.open_at`, `items`). `rules()` validates them under
 * their request keys; an unsupported filter or serves target is invalid,
 * never ignored.
 */
final readonly class LocationCriteria
{
    public const array FILTERS = ['amenities', 'hours', 'items'];

    public const array SERVES = ['point', 'address'];

    public const string OPEN_AT_PATTERN = '/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/';

    /**
     * @param  array{latitude: float, longitude: float}|null  $center
     * @param  array<string, mixed>|null  $serves  one target, `point` or `address`
     * @param  list<string>|null  $amenities
     * @param  list<string>|null  $items
     */
    public function __construct(
        public ?array $center = null,
        public ?float $maxDistance = null,
        public ?array $serves = null,
        public ?array $amenities = null,
        public ?DateTimeImmutable $openAt = null,
        public ?array $items = null,
    ) {}

    /**
     * The validation rules of `distance`, `serves`, `filters`, `context`
     * and `signals`. `distance.max` may not exceed
     * `limits.location_radius_m`.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $radius = app(Repository::class)->get('barker.limits.location_radius_m', 1_000_000);
        $radius = is_numeric($radius) ? max(0, (int) $radius) : 1_000_000;

        return [
            'context' => ['sometimes', 'array'],
            'signals' => ['sometimes', 'array'],
            'distance' => ['sometimes', 'array', 'required_array_keys:center,max'],
            'distance.center' => ['sometimes', 'array', 'required_array_keys:latitude,longitude'],
            'distance.center.latitude' => ['sometimes', 'numeric', 'between:-90,90'],
            'distance.center.longitude' => ['sometimes', 'numeric', 'between:-180,180'],
            'distance.max' => ['sometimes', 'numeric', 'min:0', 'max:'.$radius],
            'serves' => ['sometimes', 'array', self::servesRule()],
            'serves.point' => ['sometimes', 'array', 'required_array_keys:latitude,longitude'],
            'serves.point.latitude' => ['sometimes', 'numeric', 'between:-90,90'],
            'serves.point.longitude' => ['sometimes', 'numeric', 'between:-180,180'],
            'serves.address' => ['sometimes', 'array', self::addressRule()],
            'serves.address.address_country' => ['sometimes', 'nullable', 'string'],
            'serves.address.address_region' => ['sometimes', 'nullable', 'string'],
            'serves.address.postal_code' => ['sometimes', 'nullable', 'string'],
            'filters' => ['sometimes', 'array', self::filtersRule()],
            'filters.amenities' => ['sometimes', 'array', 'list'],
            'filters.amenities.*' => ['string', 'regex:'.ConfigLocationSource::AMENITY_PATTERN],
            'filters.hours' => ['sometimes', 'array', 'required_array_keys:open_at'],
            'filters.hours.open_at' => ['sometimes', 'string', self::openAtRule()],
            'filters.items' => ['sometimes', 'array', 'list', 'min:1'],
            'filters.items.*' => ['required', 'string', 'distinct'],
        ];
    }

    /**
     * The criteria from input validated against `rules()`.
     *
     * @param  array<array-key, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        $distance = self::arrayOf($validated, 'distance');
        $filters = self::arrayOf($validated, 'filters');
        $center = self::arrayOf($distance, 'center');
        $hours = self::arrayOf($filters, 'hours');
        $openAt = $hours['open_at'] ?? null;
        $serves = self::arrayOf($validated, 'serves');

        return new self(
            center: $center === [] ? null : ['latitude' => self::number($center['latitude'] ?? 0), 'longitude' => self::number($center['longitude'] ?? 0)],
            maxDistance: isset($distance['max']) ? self::number($distance['max']) : null,
            serves: $serves === [] ? null : $serves,
            amenities: isset($filters['amenities']) ? self::strings($filters['amenities']) : null,
            openAt: is_string($openAt) ? new DateTimeImmutable($openAt) : null,
            items: isset($filters['items']) ? self::strings($filters['items']) : null,
        );
    }

    /**
     * What the criteria constrain, for binding a cursor to its query.
     *
     * @return array<string, mixed>
     */
    public function fingerprint(): array
    {
        return [
            'center' => $this->center,
            'max' => $this->maxDistance,
            'serves' => $this->serves,
            'amenities' => $this->amenities,
            'open_at' => $this->openAt?->format('U.u'),
            'items' => $this->items,
        ];
    }

    private static function servesRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value) || count($value) !== 1) {
                $fail((string) __('barker::location.serves_one_target'));

                return;
            }

            $target = (string) array_key_first($value);

            if (! in_array($target, self::SERVES, true)) {
                $fail((string) __('barker::location.serves_unsupported', ['target' => $target]));
            }
        };
    }

    private static function addressRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach (['address_country', 'address_region', 'postal_code'] as $key) {
                if (is_array($value) && is_string($value[$key] ?? null) && trim($value[$key]) !== '') {
                    return;
                }
            }

            $fail((string) __('barker::location.serves_address'));
        };
    }

    private static function filtersRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach (is_array($value) ? array_keys($value) : [] as $key) {
                if (! in_array($key, self::FILTERS, true)) {
                    $fail((string) __('barker::location.filter_unsupported', ['filter' => $key]));

                    return;
                }
            }
        };
    }

    private static function openAtRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match(self::OPEN_AT_PATTERN, $value) !== 1 || ! self::isRealInstant($value)) {
                $fail((string) __('barker::location.open_at'));
            }
        };
    }

    private static function isRealInstant(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('Y-m-d', substr($value, 0, 10));

        return $date !== false && $date->format('Y-m-d') === substr($value, 0, 10)
            && (int) substr($value, 11, 2) < 24 && (int) substr($value, 14, 2) < 60 && (int) substr($value, 17, 2) < 61;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function arrayOf(array $input, string $key): array
    {
        return is_array($input[$key] ?? null) ? $input[$key] : [];
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_map(strval(...), array_filter($values, is_string(...)))) : [];
    }
}
