<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Closure;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RefactorCircus\Barker\Domains\Catalog\Data\VariantSelection;

/**
 * `get_product` option selection.
 *
 * - A variant id fixes the selection to that variant's options (the
 *   request's `selected` is ignored) and puts it first.
 * - Otherwise the effective selection is the request's, relaxed until a
 *   presentable variant matches: options are dropped from the end of the
 *   priority list, which is the selected options named in `preferences`
 *   (in that order) followed by the others (in request order).
 * - The variants are the featured one (the requested variant, else the
 *   first match) and every other presentable match.
 * - Each option value carries `exists` (some variant has it together with
 *   the rest of the selection) and `available` (one of those is
 *   purchasable: priced and not known to be unavailable).
 */
final class VariantSelector
{
    /**
     * @param  list<SelectedOption>  $selected
     * @param  list<string>  $preferences
     * @param  Closure(CatalogVariant): bool  $presentable
     * @param  Closure(CatalogVariant): bool  $purchasable
     */
    public static function select(
        CatalogItem $item,
        array $selected,
        array $preferences,
        Closure $presentable,
        Closure $purchasable,
        ?string $variantId = null,
    ): VariantSelection {
        $candidates = array_values(array_filter($item->variants, $presentable));
        $requested = $variantId === null ? null : $item->variant($variantId);

        if ($requested !== null && $presentable($requested)) {
            $effective = $requested->options;
        } else {
            $requested = null;
            $effective = self::relax($candidates, self::distinct($selected), $preferences);
        }

        $matches = array_values(array_filter($candidates, fn (CatalogVariant $variant): bool => $variant->matches($effective)));
        $featured = $requested ?? ($matches[0] ?? null);
        $variants = $featured === null ? [] : [
            $featured,
            ...array_values(array_filter($matches, fn (CatalogVariant $variant): bool => $variant->id !== $featured->id)),
        ];
        $anchor = $effective !== [] ? $effective : ($featured->options ?? []);

        return new VariantSelection($anchor, $variants, self::signals($item, $anchor, $purchasable));
    }

    /**
     * Drop options from the end of the priority list until a candidate
     * matches.
     *
     * @param  list<CatalogVariant>  $candidates
     * @param  list<SelectedOption>  $selected
     * @param  list<string>  $preferences
     * @return list<SelectedOption>
     */
    public static function relax(array $candidates, array $selected, array $preferences): array
    {
        $priority = self::priority($selected, $preferences);

        while (true) {
            foreach ($candidates as $candidate) {
                if ($candidate->matches($selected)) {
                    return $selected;
                }
            }

            $drop = array_pop($priority);

            if ($drop === null) {
                return [];
            }

            $selected = array_values(array_filter($selected, fn (SelectedOption $option): bool => $option->name !== $drop));
        }
    }

    /**
     * The selected option names, most important first.
     *
     * @param  list<SelectedOption>  $selected
     * @param  list<string>  $preferences
     * @return list<string>
     */
    private static function priority(array $selected, array $preferences): array
    {
        $names = array_map(fn (SelectedOption $option): string => $option->name, $selected);
        $preferred = array_values(array_unique(array_intersect($preferences, $names)));

        return [...$preferred, ...array_values(array_diff($names, $preferred))];
    }

    /**
     * @param  list<SelectedOption>  $selected
     * @return list<SelectedOption>
     */
    private static function distinct(array $selected): array
    {
        $distinct = [];

        foreach ($selected as $option) {
            $distinct[$option->name] ??= $option;
        }

        return array_values($distinct);
    }

    /**
     * @param  list<SelectedOption>  $anchor
     * @param  Closure(CatalogVariant): bool  $purchasable
     * @return list<array{name: string, values: list<array{label: string, available: bool, exists: bool}>}>
     */
    private static function signals(CatalogItem $item, array $anchor, Closure $purchasable): array
    {
        $options = [];

        foreach ($item->optionAxes() as $axis) {
            if ($axis->values === []) {
                continue;
            }

            $base = array_values(array_filter($anchor, fn (SelectedOption $option): bool => $option->name !== $axis->name));
            $values = [];

            foreach ($axis->values as $label) {
                $probe = [...$base, new SelectedOption($axis->name, $label)];
                $exists = false;
                $available = false;

                foreach ($item->variants as $variant) {
                    if ($variant->matches($probe)) {
                        $exists = true;
                        $available = $available || $purchasable($variant);
                    }
                }

                $values[] = ['label' => $label, 'available' => $available, 'exists' => $exists];
            }

            $options[] = ['name' => $axis->name, 'values' => $values];
        }

        return $options;
    }
}
