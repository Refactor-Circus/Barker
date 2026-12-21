<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Integrations\Showroom;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\Media;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RefactorCircus\Barker\Exceptions\InvalidMoneyException;
use RefactorCircus\Showroom\Domains\Asset\Models\AssetModel;
use RefactorCircus\Showroom\Domains\Attribute\Models\AttributeModel;
use RefactorCircus\Showroom\Domains\Attribute\Models\AttributeOptionModel;
use RefactorCircus\Showroom\Domains\Attribute\Services\Values;
use RefactorCircus\Showroom\Domains\Category\Models\CategoryModel;
use RefactorCircus\Showroom\Domains\Product\Models\ProductModel;
use RefactorCircus\Showroom\Domains\ProductModel\Models\ProductModelModel;

/**
 * Builds `CatalogItem`s from Showroom records:
 *
 * - a simple product is an item with one variant, both its own id;
 * - a variant product stands for its root product model: the item is the
 *   root model, and every presentable variant product beneath it (through
 *   a sub-model in a two-level family variant) is one `CatalogVariant`,
 *   with options from the family variant's axes.
 *
 * Only enabled products are variants, and only published ones while
 * `showroom.published_only` is on; an item left with no variant is not
 * built. Field values come from the attribute codes under
 * `showroom.attributes`.
 */
final readonly class ShowroomItems
{
    public function __construct(
        private Repository $config,
        private Translator $translator,
    ) {}

    /**
     * The item of each presentable product, keyed by product id: a simple
     * product's own item, a variant's root model's item.
     *
     * @param  list<string>  $ids
     * @return array<string, CatalogItem>
     */
    public function forProducts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $products = ProductModel::query()->whereKey($ids)->with('parent.parent')->get();
        $rootIds = [];

        foreach ($products as $product) {
            if ($product->parent !== null) {
                $rootIds[] = $product->parent->rootModel()->id;
            }
        }

        $roots = $this->rootItems($rootIds);
        $items = [];

        foreach ($products as $product) {
            $item = $product->parent === null
                ? ($this->presentable($product) ? $this->simpleItem($product) : null)
                : ($roots[$product->parent->rootModel()->id] ?? null);

            if ($item?->variant($product->id) !== null) {
                $items[$product->id] = $item;
            }
        }

        return $items;
    }

    /**
     * The item of each product model, root or sub-model, keyed by model id.
     *
     * @param  list<string>  $ids
     * @return array<string, CatalogItem>
     */
    public function forModels(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $models = ProductModelModel::query()->whereKey($ids)->with('parent')->get();
        $roots = $this->rootItems($models->map(fn (ProductModelModel $model): string => $model->rootModel()->id)->all());
        $items = [];

        foreach ($models as $model) {
            if (isset($roots[$model->rootModel()->id])) {
                $items[$model->id] = $roots[$model->rootModel()->id];
            }
        }

        return $items;
    }

    /**
     * Whether a product may be offered: enabled, and published while
     * `showroom.published_only` is on.
     */
    public function presentable(ProductModel $product): bool
    {
        return $product->enabled && (! $this->publishedOnly() || $product->published_version !== null);
    }

    public function publishedOnly(): bool
    {
        $value = $this->config->get('barker.showroom.published_only', true);

        return is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, CatalogItem>
     */
    private function rootItems(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $roots = ProductModelModel::query()
            ->whereKey(array_values(array_unique($ids)))
            ->with([
                'familyVariant.variantAttributes.options',
                'categories.parent',
                'assets',
                'products.categories.parent',
                'products.assets',
                'children.categories.parent',
                'children.assets',
                'children.products.categories.parent',
                'children.products.assets',
            ])
            ->get();

        $items = [];

        foreach ($roots as $root) {
            $item = $this->modelItem($root);

            if ($item !== null) {
                $items[$root->id] = $item;
            }
        }

        return $items;
    }

    private function simpleItem(ProductModel $product): CatalogItem
    {
        $title = $this->text($product->allValues(), 'title') ?? $product->identifier;

        return new CatalogItem(
            id: $product->id,
            title: $title,
            variants: [new CatalogVariant(
                id: $product->id,
                title: $title,
                price: $this->money($product->allValues(), 'price'),
                compareAtPrice: $this->money($product->allValues(), 'compare_at_price'),
                sku: $product->identifier,
                purchasable: $product,
            )],
            description: $this->plain($this->text($product->allValues(), 'description')),
            html: $this->html($this->text($product->allValues(), 'description')),
            categories: $this->categoryCodes($product->allCategories()),
            handle: $product->slug,
            media: $this->media($product->allAssets()),
            sourceUpdatedAt: $this->updatedAt($product->changed_at ?? $product->updated_at),
            attributes: $product->allValues(),
        );
    }

    private function modelItem(ProductModelModel $root): ?CatalogItem
    {
        $title = $this->text($root->allValues(), 'title') ?? $root->code;
        $description = $this->text($root->allValues(), 'description');
        $axes = $this->axes($root);
        $variants = [];
        $categories = $root->allCategories();
        $updatedAt = $root->updated_at;

        foreach ($this->variantProducts($root) as $product) {
            if (! $this->presentable($product)) {
                continue;
            }

            $variants[] = $this->variant($product, $title, $description, $axes);
            $categories = $categories->merge($product->allCategories());
            $changed = $product->changed_at ?? $product->updated_at;
            $updatedAt = $changed !== null && ($updatedAt === null || $changed->greaterThan($updatedAt)) ? $changed : $updatedAt;
        }

        if ($variants === []) {
            return null;
        }

        return new CatalogItem(
            id: $root->id,
            title: $title,
            variants: $variants,
            description: $this->plain($description),
            html: $this->html($description),
            categories: $this->categoryCodes($categories),
            media: $this->media($root->allAssets()),
            sourceUpdatedAt: $this->updatedAt($updatedAt),
            attributes: $root->allValues(),
        );
    }

    /**
     * Every variant product under a root model, in identifier order, each
     * with its parent chain set so its values inherit without a query.
     *
     * @return list<ProductModel>
     */
    private function variantProducts(ProductModelModel $root): array
    {
        $products = [];

        foreach ($root->products as $product) {
            $products[] = $product->setRelation('parent', $root);
        }

        foreach ($root->children as $child) {
            $child->setRelation('parent', $root)->setRelation('familyVariant', $root->familyVariant);

            foreach ($child->products as $product) {
                $products[] = $product->setRelation('parent', $child);
            }
        }

        usort($products, fn (ProductModel $a, ProductModel $b): int => strcmp($a->identifier, $b->identifier));

        return $products;
    }

    /**
     * The family variant's axes, from the first variant level down.
     *
     * @return list<AttributeModel>
     */
    private function axes(ProductModelModel $root): array
    {
        $variant = $root->familyVariant;
        $axes = [];

        for ($level = 1; $level <= $variant->levels; $level++) {
            foreach ($variant->axesAt($level) as $attribute) {
                $axes[] = $attribute;
            }
        }

        return $axes;
    }

    /**
     * @param  list<AttributeModel>  $axes
     */
    private function variant(ProductModel $product, string $itemTitle, ?string $itemDescription, array $axes): CatalogVariant
    {
        $values = $product->allValues();
        $options = [];

        foreach ($axes as $axis) {
            $option = $this->option($axis, $values);

            if ($option !== null) {
                $options[] = $option;
            }
        }

        $title = $this->text($values, 'title') ?? $itemTitle;

        if ($title === $itemTitle && $options !== []) {
            $title .= ' - '.implode(' / ', array_map(fn (SelectedOption $option): string => $option->label, $options));
        }

        $description = $this->text($values, 'description');

        return new CatalogVariant(
            id: $product->id,
            title: $title,
            price: $this->money($values, 'price'),
            compareAtPrice: $this->money($values, 'compare_at_price'),
            options: $options,
            sku: $product->identifier,
            purchasable: $product,
            description: $description === $itemDescription ? null : $this->plain($description),
        );
    }

    /**
     * A variant's value on one axis: the axis's label as the name, the
     * option's label (select types) or the value as the label.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $values
     */
    private function option(AttributeModel $axis, array $values): ?SelectedOption
    {
        $value = $this->slot($values, $axis->code);

        if (! is_scalar($value) || $value === '') {
            return null;
        }

        $code = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        $name = $this->label($axis->labels) ?? $axis->code;

        /** @var AttributeOptionModel|null $option */
        $option = $axis->options->first(fn (AttributeOptionModel $option): bool => $option->code === $code);

        if ($option !== null) {
            return new SelectedOption($name, $this->label($option->labels) ?? $option->code, $option->code);
        }

        return new SelectedOption($name, $code);
    }

    /**
     * The text of a configured field (`showroom.attributes.{field}`), or
     * null when it is unset or holds no text.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $values
     */
    private function text(array $values, string $field): ?string
    {
        $code = $this->attribute($field);
        $value = $code === null ? null : $this->slot($values, $code);

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * The price of a configured price field: the entry in `currency`, else
     * the first. A malformed amount is no price.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $values
     */
    private function money(array $values, string $field): ?Money
    {
        $code = $this->attribute($field);
        $prices = $code === null ? null : $this->slot($values, $code);

        if (! is_array($prices)) {
            return null;
        }

        $currency = $this->currency();
        $chosen = null;

        foreach ($prices as $price) {
            if (! is_array($price) || ! is_string($price['currency'] ?? null)) {
                continue;
            }

            $chosen ??= $price;

            if (strtoupper($price['currency']) === $currency) {
                $chosen = $price;

                break;
            }
        }

        if ($chosen === null) {
            return null;
        }

        $amount = $chosen['amount'] ?? null;

        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return null;
        }

        try {
            return Money::fromDecimal(is_float($amount) ? (string) $amount : $amount, strtoupper($chosen['currency']));
        } catch (InvalidMoneyException) {
            return null;
        }
    }

    /**
     * The data of one attribute: the all-channels slot, else the first
     * channel's; within it the all-locales slot, the app locale, or the
     * first locale.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $values
     */
    private function slot(array $values, string $code): mixed
    {
        $channels = $values[$code] ?? null;

        if (! is_array($channels) || $channels === []) {
            return null;
        }

        $locales = $channels[Values::ALL_CHANNELS] ?? reset($channels);

        if ($locales === []) {
            return null;
        }

        $locale = $this->translator->getLocale();

        if (array_key_exists(Values::ALL_LOCALES, $locales)) {
            return $locales[Values::ALL_LOCALES];
        }

        foreach ($locales as $key => $data) {
            if ((string) $key === $locale || str_starts_with((string) $key, $locale.'_')) {
                return $data;
            }
        }

        return reset($locales);
    }

    /**
     * A labels map's text in the app locale, else its first.
     *
     * @param  array<string, string>|null  $labels
     */
    private function label(?array $labels): ?string
    {
        if ($labels === null || $labels === []) {
            return null;
        }

        $label = $labels[$this->translator->getLocale()] ?? reset($labels);

        return $label === '' ? null : $label;
    }

    private function attribute(string $field): ?string
    {
        $code = $this->config->get("barker.showroom.attributes.{$field}");

        return is_string($code) && trim($code) !== '' ? trim($code) : null;
    }

    private function currency(): string
    {
        $currency = $this->config->get('barker.currency', 'USD');

        return is_string($currency) && $currency !== '' ? strtoupper($currency) : 'USD';
    }

    private function plain(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $plain = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));

        return $plain === '' ? null : $plain;
    }

    /**
     * The text as HTML, when it holds markup.
     */
    private function html(?string $text): ?string
    {
        return $text !== null && $text !== strip_tags($text) ? $text : null;
    }

    /**
     * Each category's code and every ancestor's, so a filter on a parent
     * category matches as Showroom's subtree search does.
     *
     * @param  EloquentCollection<int, CategoryModel>  $categories
     * @return list<string>
     */
    private function categoryCodes(EloquentCollection $categories): array
    {
        $codes = [];

        foreach ($categories as $category) {
            for ($node = $category; $node !== null; $node = $node->parent) {
                $codes[$node->code] = true;
            }
        }

        $codes = array_map(strval(...), array_keys($codes));
        sort($codes);

        return $codes;
    }

    /**
     * @param  EloquentCollection<int, AssetModel>  $assets
     * @return list<Media>
     */
    private function media(EloquentCollection $assets): array
    {
        $media = [];

        foreach ($assets as $asset) {
            if (! $asset->isImage()) {
                continue;
            }

            $url = $asset->url();
            $media[] = new Media(
                url: preg_match('#^https?://#i', $url) === 1 ? $url : URL::to($url),
                altText: $this->label($asset->labels),
            );
        }

        return $media;
    }

    private function updatedAt(?Carbon $at): ?CarbonImmutable
    {
        return $at?->toImmutable();
    }
}
