<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use Carbon\CarbonImmutable;

/**
 * One product as a `CatalogSource` gives it: what Barker prices, filters
 * and presents. Immutable.
 *
 * - `variants` holds at least one variant; the first is the featured one.
 *   A simple product has a single variant.
 * - `description` is plain text; `html` an optional HTML rendition.
 * - `requiresConfiguration` marks items that need questions answered
 *   (`OptionSource`) beyond their variant options.
 * - `attributes` are handed to product extensions and never rendered.
 */
final readonly class CatalogItem
{
    /**
     * @param  list<CatalogVariant>  $variants
     * @param  list<ProductOption>  $options
     * @param  list<string>  $categories
     * @param  list<Media>  $media
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $id,
        public string $title,
        public array $variants,
        public ?string $description = null,
        public ?string $html = null,
        public array $options = [],
        public array $categories = [],
        public ?string $url = null,
        public ?string $handle = null,
        public array $media = [],
        public array $tags = [],
        public bool $requiresConfiguration = false,
        public ?CarbonImmutable $sourceUpdatedAt = null,
        public array $attributes = [],
    ) {}

    /**
     * The featured variant: the first.
     */
    public function featured(): ?CatalogVariant
    {
        return $this->variants[0] ?? null;
    }

    public function variant(string $id): ?CatalogVariant
    {
        foreach ($this->variants as $variant) {
            if ($variant->id === $id) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * The option axes: the item's own, else those its variants carry, in
     * the order first seen.
     *
     * @return list<ProductOption>
     */
    public function optionAxes(): array
    {
        if ($this->options !== []) {
            return $this->options;
        }

        $labels = [];

        foreach ($this->variants as $variant) {
            foreach ($variant->options as $option) {
                $labels[$option->name][$option->label] = true;
            }
        }

        $axes = [];

        foreach ($labels as $name => $values) {
            $axes[] = new ProductOption((string) $name, array_map(strval(...), array_keys($values)));
        }

        return $axes;
    }
}
