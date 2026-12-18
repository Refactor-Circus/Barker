<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Data;

use RefactorCircus\Keystone\Data\Data;

/**
 * A `search_locations` request (`location_search.json#/$defs/search_request`):
 * free-text `query`, the shared criteria, and `pagination{limit, cursor}`.
 * Every input is optional; `{}` is a bounded browse.
 */
final readonly class SearchLocationsData extends Data
{
    public function __construct(
        public ?string $query = null,
        public LocationCriteria $criteria = new LocationCriteria,
        public ?int $limit = null,
        public ?string $cursor = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'query' => ['sometimes', 'string'],
            ...LocationCriteria::rules(),
            'pagination' => ['sometimes', 'array'],
            'pagination.limit' => ['sometimes', 'integer', 'min:1'],
            'pagination.cursor' => ['sometimes', 'string'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $validated
     * @return array<array-key, mixed>
     */
    protected static function prepare(array $validated): array
    {
        $pagination = is_array($validated['pagination'] ?? null) ? $validated['pagination'] : [];

        return [
            'query' => $validated['query'] ?? null,
            'criteria' => LocationCriteria::fromValidated($validated),
            'limit' => $pagination['limit'] ?? null,
            'cursor' => $pagination['cursor'] ?? null,
        ];
    }
}
