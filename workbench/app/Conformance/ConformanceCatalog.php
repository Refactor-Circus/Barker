<?php

declare(strict_types=1);

namespace Workbench\App\Conformance;

use JsonException;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductOption;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RuntimeException;

/**
 * The catalog the official UCP conformance suite runs against
 * (`workbench/conformance/catalog.json`): products with variants, prices
 * in minor units and option axes. Search matches the query in a title or
 * description, case-insensitively; lookup resolves a product id
 * (featured), a variant id or a SKU (exact).
 */
final class ConformanceCatalog implements CatalogSource
{
    /**
     * @var array<string, CatalogItem>|null
     */
    private ?array $items = null;

    public function __construct(private readonly string $path) {}

    public function search(SearchCatalogData $query, int $page, int $perPage): CatalogPage
    {
        $needle = strtolower(trim((string) $query->query));
        $matches = array_values(array_filter(
            $this->items(),
            fn (CatalogItem $item): bool => $needle === ''
                || str_contains(strtolower($item->title), $needle)
                || str_contains(strtolower((string) $item->description), $needle),
        ));

        return new CatalogPage(array_slice($matches, ($page - 1) * $perPage, $perPage), count($matches) > $page * $perPage);
    }

    public function resolve(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $resolved[$id] = $this->find($id);
        }

        return $resolved;
    }

    private function find(string $id): ?ResolvedInput
    {
        foreach ($this->items() as $item) {
            if ($item->id === $id) {
                return new ResolvedInput($item, null, ResolvedInput::FEATURED);
            }

            foreach ($item->variants as $variant) {
                if ($variant->id === $id || ($variant->sku !== null && $variant->sku === $id)) {
                    return new ResolvedInput($item, $variant->id, ResolvedInput::EXACT);
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, CatalogItem>
     */
    private function items(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }

        try {
            $products = json_decode((string) file_get_contents($this->path), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("The conformance catalog [{$this->path}] is not valid JSON.", 0, $exception);
        }

        $items = [];

        foreach (is_array($products) ? $products : [] as $product) {
            $item = $this->item($product);
            $items[$item->id] = $item;
        }

        return $this->items = $items;
    }

    /**
     * @param  array<string, mixed>  $product
     */
    private function item(array $product): CatalogItem
    {
        $currency = (string) ($product['currency'] ?? 'USD');
        $variants = [];

        foreach ($product['variants'] as $variant) {
            $variants[] = new CatalogVariant(
                id: (string) $variant['id'],
                title: (string) ($variant['title'] ?? $product['title']),
                price: Money::fromMinor((int) $variant['price'], $currency),
                options: array_map(
                    fn (int|string $name, mixed $label): SelectedOption => new SelectedOption((string) $name, (string) $label),
                    array_keys($variant['options'] ?? []),
                    array_values($variant['options'] ?? []),
                ),
                sku: isset($variant['sku']) ? (string) $variant['sku'] : null,
            );
        }

        return new CatalogItem(
            id: (string) $product['id'],
            title: (string) $product['title'],
            variants: $variants,
            description: isset($product['description']) ? (string) $product['description'] : null,
            options: array_map(
                fn (int|string $name, mixed $values): ProductOption => new ProductOption((string) $name, array_values((array) $values)),
                array_keys($product['options'] ?? []),
                array_values($product['options'] ?? []),
            ),
            categories: $product['categories'] ?? [],
        );
    }
}
