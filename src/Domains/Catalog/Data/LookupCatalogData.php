<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use RefactorCircus\Barker\Domains\Catalog\Support\CatalogFilters;
use RefactorCircus\Keystone\Data\Data;

/**
 * Input of `LookupCatalogAction` (`lookup_request`): the identifiers to
 * resolve (product id, variant id or SKU), filters and context. The batch
 * cap (`limits.lookup_ids`) is the action's: past it the answer is
 * `request_too_large`, not a validation error.
 */
final readonly class LookupCatalogData extends Data
{
    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $signals
     * @param  array<string, mixed>  $attribution
     */
    public function __construct(
        public array $ids,
        public array $filters = [],
        public array $context = [],
        public array $signals = [],
        public array $attribution = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'string', 'max:255'],
            ...CatalogFilters::rules(),
            'signals' => ['sometimes', 'array'],
            'attribution' => ['sometimes', 'array'],
        ];
    }

    /**
     * The identifiers once each, in request order.
     *
     * @return list<string>
     */
    public function distinctIds(): array
    {
        return array_values(array_unique(array_map(strval(...), $this->ids)));
    }
}
