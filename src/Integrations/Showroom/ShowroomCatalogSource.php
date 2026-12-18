<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Integrations\Showroom;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Showroom\Domains\ExternalId\Services\ExternalIds;
use RefactorCircus\Showroom\Domains\Product\Models\ProductModel;
use RefactorCircus\Showroom\Domains\Search\Contracts\SearchEngine;
use RefactorCircus\Showroom\Domains\Search\Data\ProductQuery;

/**
 * The catalog source while `showroom.enabled` is on (AC 62).
 *
 * - `search()` runs Showroom's `SearchEngine` over enabled products (and
 *   published ones while `showroom.published_only` is on), narrowed to the
 *   one category the filters name, if exactly one. Variant products found
 *   collapse into their root model's item, in the order first found.
 * - `resolve()` matches, in turn: a product id (`exact`, with the
 *   variant), a product model id (`featured`), a product identifier (SKU,
 *   case-insensitive, `exact`) and, with `showroom.external_source` set,
 *   an external id in that source (`alias`).
 */
final readonly class ShowroomCatalogSource implements CatalogSource
{
    public function __construct(
        private SearchEngine $engine,
        private ShowroomItems $items,
        private ExternalIds $externalIds,
        private Repository $config,
    ) {}

    public function search(SearchCatalogData $query, int $page, int $perPage): CatalogPage
    {
        $text = $query->query === null ? null : trim($query->query);

        $results = $this->engine->search(new ProductQuery(
            search: $text === '' ? null : $text,
            enabled: true,
            category: $this->category($query),
            published: $this->items->publishedOnly() ? true : null,
            page: max(1, $page),
            perPage: max(1, $perPage),
        ));

        $byProduct = $this->items->forProducts(array_values(array_map(strval(...), $results->ids)));
        $items = [];

        foreach ($results->ids as $id) {
            $item = $byProduct[(string) $id] ?? null;

            if ($item !== null) {
                $items[$item->id] ??= $item;
            }
        }

        return new CatalogPage(array_values($items), max(1, $page) * max(1, $perPage) < $results->total);
    }

    public function resolve(array $ids): array
    {
        /** @var array<string, ResolvedInput|null> $resolved */
        $resolved = array_fill_keys($ids, null);
        $pending = array_values(array_unique($ids));

        $pending = $this->resolveProducts($resolved, $pending);
        $pending = $this->resolveModels($resolved, $pending);
        $pending = $this->resolveIdentifiers($resolved, $pending);
        $this->resolveAliases($resolved, $pending);

        return $resolved;
    }

    /**
     * Product ids: the product's item, `exact` on that product.
     *
     * @param  array<string, ResolvedInput|null>  $resolved
     * @param  list<string>  $pending
     * @return list<string>
     */
    private function resolveProducts(array &$resolved, array $pending): array
    {
        foreach ($this->items->forProducts($pending) as $id => $item) {
            $resolved[$id] = new ResolvedInput($item, $id, ResolvedInput::EXACT);
        }

        return $this->unresolved($resolved, $pending);
    }

    /**
     * Product model ids: the root model's item, `featured`.
     *
     * @param  array<string, ResolvedInput|null>  $resolved
     * @param  list<string>  $pending
     * @return list<string>
     */
    private function resolveModels(array &$resolved, array $pending): array
    {
        foreach ($this->items->forModels($pending) as $id => $item) {
            $resolved[$id] = new ResolvedInput($item, null, ResolvedInput::FEATURED);
        }

        return $this->unresolved($resolved, $pending);
    }

    /**
     * Product identifiers (SKUs), compared case-insensitively: `exact`.
     *
     * @param  array<string, ResolvedInput|null>  $resolved
     * @param  list<string>  $pending
     * @return list<string>
     */
    private function resolveIdentifiers(array &$resolved, array $pending): array
    {
        if ($pending === []) {
            return [];
        }

        $lowered = array_values(array_unique(array_map(mb_strtolower(...), $pending)));

        /** @var array<string, string> $productIds identifier (lowercased) => product id */
        $productIds = ProductModel::query()
            ->whereRaw('LOWER(identifier) IN ('.implode(', ', array_fill(0, count($lowered), '?')).')', $lowered)
            ->pluck('id', 'identifier')
            ->mapWithKeys(fn (mixed $id, string $identifier): array => [mb_strtolower($identifier) => (string) $id])
            ->all();

        $this->resolveThrough($resolved, $pending, $productIds, fn (string $input): string => mb_strtolower($input), ResolvedInput::EXACT);

        return $this->unresolved($resolved, $pending);
    }

    /**
     * External ids under `showroom.external_source`: `alias`.
     *
     * @param  array<string, ResolvedInput|null>  $resolved
     * @param  list<string>  $pending
     */
    private function resolveAliases(array &$resolved, array $pending): void
    {
        $source = $this->config->get('barker.showroom.external_source');

        if ($pending === [] || ! is_string($source) || trim($source) === '') {
            return;
        }

        $holders = $this->externalIds->find(ProductModel::class, trim($source), $pending);

        $this->resolveThrough($resolved, $pending, $holders, fn (string $input): string => $input, ResolvedInput::ALIAS);
    }

    /**
     * Resolve each input whose key names a product, with the given match.
     *
     * @param  array<string, ResolvedInput|null>  $resolved
     * @param  list<string>  $pending
     * @param  array<string, string>  $productIds  key => product id
     * @param  callable(string): string  $key
     */
    private function resolveThrough(array &$resolved, array $pending, array $productIds, callable $key, string $match): void
    {
        $items = $this->items->forProducts(array_values(array_unique($productIds)));

        foreach ($pending as $input) {
            $productId = $productIds[$key($input)] ?? null;
            $item = $productId === null ? null : ($items[$productId] ?? null);

            if ($productId !== null && $item instanceof CatalogItem) {
                $resolved[$input] = new ResolvedInput($item, $productId, $match);
            }
        }
    }

    /**
     * @param  array<string, ResolvedInput|null>  $resolved
     * @param  list<string>  $pending
     * @return list<string>
     */
    private function unresolved(array $resolved, array $pending): array
    {
        return array_values(array_filter($pending, fn (string $id): bool => ($resolved[$id] ?? null) === null));
    }

    /**
     * The one category the filters name, so Showroom narrows the search;
     * with several, Barker's own filter applies them after.
     */
    private function category(SearchCatalogData $query): ?string
    {
        $categories = $query->filters['categories'] ?? null;

        if (! is_array($categories) || count($categories) !== 1) {
            return null;
        }

        $category = reset($categories);

        return is_string($category) && $category !== '' ? $category : null;
    }
}
