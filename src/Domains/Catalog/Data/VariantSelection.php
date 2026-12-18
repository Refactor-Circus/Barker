<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * The outcome of `VariantSelector`: the effective selection (or the
 * featured variant's options), the variants to present (featured first),
 * and each option value's `available` / `exists` relative to the
 * selection.
 */
final readonly class VariantSelection
{
    /**
     * @param  list<SelectedOption>  $selected
     * @param  list<CatalogVariant>  $variants
     * @param  list<array{name: string, values: list<array{label: string, available: bool, exists: bool}>}>  $options
     */
    public function __construct(
        public array $selected,
        public array $variants,
        public array $options,
    ) {}
}
