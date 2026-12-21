<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\Media;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RefactorCircus\Barker\Domains\Catalog\Data\VariantSelection;

/**
 * The one writer of the protocol's product and variant fields
 * (`product.json`, `variant.json`, lookup's `lookup_variant` and
 * get_product's `detail_product`). Extensions only reach `metadata`,
 * which this presenter places.
 *
 * - `description.plain` falls back to the title;
 * - `price_range` (and `list_price_range` when a variant has a list
 *   price) is computed over the presented variants;
 * - categories carry `catalog.taxonomy`;
 * - `url`, `handle`, `media` and `tags` pass through;
 * - amounts are the `Money` minor units: integers, at most 2^53 − 1.
 */
final readonly class ProductPresenter
{
    public function __construct(private Repository $config) {}

    /**
     * @param  list<CatalogVariant>  $variants  the variants to present, featured first, each priced in the sheet
     * @param  array<string, list<array{id: string, match: string}>>  $inputs  lookup correlation per variant id
     * @param  array<string, mixed>  $metadata  product `metadata` from the extensions
     * @param  array<string, array<string, mixed>>  $variantMetadata  variant id => variant `metadata`
     * @return array<string, mixed>
     */
    public function present(
        CatalogItem $item,
        array $variants,
        PriceSheet $sheet,
        array $inputs = [],
        ?VariantSelection $selection = null,
        array $metadata = [],
        array $variantMetadata = [],
    ): array {
        $presented = [];
        $prices = [];
        $listPrices = [];
        $hasListPrice = false;

        foreach ($variants as $variant) {
            $price = $sheet->priceOf($variant);

            if ($price === null) {
                continue;
            }

            $prices[] = $price;
            $listPrice = $sheet->listPrices[$variant->id] ?? null;
            $listPrices[] = $listPrice ?? $price;
            $hasListPrice = $hasListPrice || $listPrice !== null;

            $presented[] = $this->variant($item, $variant, $price, $listPrice, $sheet, $inputs[$variant->id] ?? null, $variantMetadata[$variant->id] ?? []);
        }

        $product = [
            'id' => $item->id,
            ...($item->handle === null ? [] : ['handle' => $item->handle]),
            'title' => $item->title,
            'description' => $this->description($item->description, $item->title, $item->html),
            ...($item->url === null ? [] : ['url' => $item->url]),
            ...($item->categories === [] ? [] : ['categories' => $this->categories($item->categories)]),
            'price_range' => self::range($prices),
        ];

        $listRange = $hasListPrice ? self::range($listPrices) : null;

        if ($listRange !== null) {
            $product['list_price_range'] = $listRange;
        }

        if ($item->media !== []) {
            $product['media'] = array_map(fn (Media $media): array => $media->toArray(), $item->media);
        }

        $selected = null;

        if ($selection === null) {
            $options = $this->options($item);
        } else {
            $options = $selection->options;
            $selected = $selection->selected;
        }

        if ($options !== []) {
            $product['options'] = $options;
        }

        if ($selected !== null && $options !== []) {
            $product['selected'] = array_map(fn (SelectedOption $option): array => $option->toArray(), $selected);
        }

        $product['variants'] = $presented;

        if ($item->tags !== []) {
            $product['tags'] = $item->tags;
        }

        if ($metadata !== []) {
            $product['metadata'] = $metadata;
        }

        return $product;
    }

    /**
     * `{min, max}` over prices in the first price's currency.
     *
     * @param  list<Money>  $prices
     * @return array{min: array{amount: int, currency: string}, max: array{amount: int, currency: string}}|null
     */
    public static function range(array $prices): ?array
    {
        if ($prices === []) {
            return null;
        }

        $currency = $prices[0]->currency;
        $min = $max = $prices[0]->amount;

        foreach ($prices as $price) {
            if ($price->currency === $currency) {
                $min = min($min, $price->amount);
                $max = max($max, $price->amount);
            }
        }

        return [
            'min' => Money::fromMinor($min, $currency)->toArray(),
            'max' => Money::fromMinor($max, $currency)->toArray(),
        ];
    }

    /**
     * @param  list<array{id: string, match: string}>|null  $inputs
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function variant(CatalogItem $item, CatalogVariant $variant, Money $price, ?Money $listPrice, PriceSheet $sheet, ?array $inputs, array $metadata): array
    {
        $presented = [
            'id' => $variant->id,
            ...($variant->sku === null ? [] : ['sku' => $variant->sku]),
            'title' => $variant->title,
            'description' => $this->description($variant->description ?? $item->description, $variant->title),
            'price' => $price->toArray(),
        ];

        if ($listPrice !== null) {
            $presented['list_price'] = $listPrice->toArray();
        }

        $availability = ($sheet->availability[$variant->id] ?? null)?->toArray() ?? [];

        if ($availability !== []) {
            $presented['availability'] = $availability;
        }

        if ($variant->options !== []) {
            $presented['options'] = array_map(fn (SelectedOption $option): array => $option->toArray(), $variant->options);
        }

        if ($metadata !== []) {
            $presented['metadata'] = $metadata;
        }

        if ($inputs !== null && $inputs !== []) {
            $presented['inputs'] = $inputs;
        }

        return $presented;
    }

    /**
     * @return array{plain: string, html?: string}
     */
    private function description(?string $plain, string $title, ?string $html = null): array
    {
        $description = ['plain' => $plain !== null && trim($plain) !== '' ? $plain : $title];

        if ($html !== null && $html !== '') {
            $description['html'] = $html;
        }

        return $description;
    }

    /**
     * @param  list<string>  $categories
     * @return list<array{value: string, taxonomy: string}>
     */
    private function categories(array $categories): array
    {
        $taxonomy = $this->config->get('barker.catalog.taxonomy', 'merchant');
        $taxonomy = is_string($taxonomy) && $taxonomy !== '' ? $taxonomy : 'merchant';

        return array_map(fn (string $value): array => ['value' => $value, 'taxonomy' => $taxonomy], $categories);
    }

    /**
     * @return list<array{name: string, values: list<array{label: string}>}>
     */
    private function options(CatalogItem $item): array
    {
        $options = [];

        foreach ($item->optionAxes() as $axis) {
            if ($axis->values !== []) {
                $options[] = ['name' => $axis->name, 'values' => array_map(fn (string $label): array => ['label' => $label], $axis->values)];
            }
        }

        return $options;
    }
}
