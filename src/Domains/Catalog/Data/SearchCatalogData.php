<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use RefactorCircus\Barker\Domains\Catalog\Support\CatalogFilters;
use RefactorCircus\Keystone\Data\Data;

/**
 * Input of `SearchCatalogAction` (`search_request`): the query, filters,
 * pagination and the platform's context, signals and attribution. Unknown
 * fields are ignored; REST and MCP validate it with the same rules.
 */
final readonly class SearchCatalogData extends Data
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $pagination
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $signals
     * @param  array<string, mixed>  $attribution
     */
    public function __construct(
        public ?string $query = null,
        public array $filters = [],
        public array $pagination = [],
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
            'query' => ['nullable', 'string', 'max:1024'],
            ...CatalogFilters::rules(),
            'pagination' => ['sometimes', 'array'],
            'pagination.cursor' => ['sometimes', 'string', 'max:2048'],
            'pagination.limit' => ['sometimes', 'integer', 'min:1', 'max:'.max(1, (int) config('barker.limits.page_size_max', 50))],
            'signals' => ['sometimes', 'array'],
            'attribution' => ['sometimes', 'array'],
        ];
    }

    /**
     * Whether the search names something to look for: a query or a filter.
     */
    public function hasInput(): bool
    {
        return ($this->query !== null && trim($this->query) !== '') || $this->filters !== [];
    }

    /**
     * The requested page size, or the default (`search.default_limit`).
     */
    public function limit(): int
    {
        $limit = $this->pagination['limit'] ?? null;

        if (is_numeric($limit)) {
            return max(1, (int) $limit);
        }

        return max(1, (int) config('barker.search.default_limit', 10));
    }

    public function cursor(): ?string
    {
        $cursor = $this->pagination['cursor'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
