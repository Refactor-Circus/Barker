<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Data;

use RefactorCircus\Keystone\Data\Data;

/**
 * A `lookup_locations` request (`location_lookup.json#/$defs/lookup_request`):
 * at least one id, refined by the shared criteria.
 */
final readonly class LookupLocationsData extends Data
{
    /**
     * @param  list<string>  $ids  exactly as supplied, duplicates included
     */
    public function __construct(
        public array $ids,
        public LocationCriteria $criteria = new LocationCriteria,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'list', 'min:1'],
            'ids.*' => ['required', 'string'],
            ...LocationCriteria::rules(),
        ];
    }

    /**
     * The ids in request order, each once.
     *
     * @return list<string>
     */
    public function distinctIds(): array
    {
        return array_values(array_unique($this->ids));
    }

    /**
     * @param  array<array-key, mixed>  $validated
     * @return array<array-key, mixed>
     */
    protected static function prepare(array $validated): array
    {
        $ids = is_array($validated['ids'] ?? null) ? $validated['ids'] : [];

        return [
            'ids' => array_values(array_map(strval(...), array_filter($ids, is_string(...)))),
            'criteria' => LocationCriteria::fromValidated($validated),
        ];
    }
}
