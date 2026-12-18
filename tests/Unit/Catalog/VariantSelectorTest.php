<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RefactorCircus\Barker\Domains\Catalog\Data\VariantSelection;
use RefactorCircus\Barker\Domains\Catalog\Support\VariantSelector;

function selectorItem(): CatalogItem
{
    return new CatalogItem('shirt', 'Shirt', [
        catalogVariant('red-s', 1000, ['Color' => 'Red', 'Size' => 'S']),
        catalogVariant('red-m', 1000, ['Color' => 'Red', 'Size' => 'M']),
        catalogVariant('blue-m', 1000, ['Color' => 'Blue', 'Size' => 'M']),
        catalogVariant('blue-l', null, ['Color' => 'Blue', 'Size' => 'L']),
    ]);
}

/**
 * @param  array<string, string>  $selected
 * @param  list<string>  $preferences
 */
function selectVariants(array $selected = [], array $preferences = [], ?string $variantId = null, ?Closure $purchasable = null): VariantSelection
{
    $priced = fn (CatalogVariant $variant): bool => $variant->price !== null;

    return VariantSelector::select(
        selectorItem(),
        array_map(fn (string $name, string $label): SelectedOption => new SelectedOption($name, $label), array_keys($selected), array_values($selected)),
        $preferences,
        $priced,
        $purchasable ?? $priced,
        $variantId,
    );
}

/**
 * @return list<string>
 */
function selectedIds(VariantSelection $selection): array
{
    return array_map(fn (CatalogVariant $variant): string => $variant->id, $selection->variants);
}

it('falls back to the featured variant\'s options when nothing survives relaxation', function () {
    $selection = selectVariants(['Color' => 'Green', 'Size' => 'L']);

    expect(selectedIds($selection))->toBe(['red-s', 'red-m', 'blue-m'])
        ->and($selection->selected[1]->label)->toBe('S');
});

it('features the first presentable variant with no selection', function () {
    $selection = selectVariants();

    expect(selectedIds($selection))->toBe(['red-s', 'red-m', 'blue-m'])
        ->and(array_map(fn (SelectedOption $option): array => $option->toArray(), $selection->selected))->toBe([['name' => 'Color', 'label' => 'Red'], ['name' => 'Size', 'label' => 'S']]);
});

it('never offers an unpresentable variant, even when requested', function () {
    expect(selectedIds(selectVariants(['Color' => 'Blue', 'Size' => 'L'])))->not->toContain('blue-l')
        ->and(selectedIds(selectVariants(variantId: 'blue-l'))[0])->toBe('red-s');
});

it('relaxes in preference order, then request order', function (array $selected, array $preferences, array $kept) {
    $selection = selectVariants($selected, $preferences);

    expect(array_map(fn (SelectedOption $option): string => $option->name, $selection->selected))->toBe($kept);
})->with([
    'preferences keep Size' => [['Color' => 'Green', 'Size' => 'M'], ['Size'], ['Size']],
    'preferences keep Color' => [['Size' => 'L', 'Color' => 'Red'], ['Color'], ['Color']],
    'request order keeps the first' => [['Size' => 'S', 'Color' => 'Blue'], [], ['Size']],
    'a full match keeps everything' => [['Color' => 'Blue', 'Size' => 'M'], [], ['Color', 'Size']],
]);

it('signals exists and available per value against the rest of the selection', function () {
    $selection = selectVariants(['Color' => 'Blue'], purchasable: fn (CatalogVariant $variant): bool => $variant->price !== null && $variant->id !== 'blue-m');

    $size = collect($selection->options)->firstWhere('name', 'Size');

    expect($size['values'])->toBe([
        ['label' => 'S', 'available' => false, 'exists' => false],
        ['label' => 'M', 'available' => false, 'exists' => true],
        ['label' => 'L', 'available' => false, 'exists' => true],
    ]);
});

it('matches an option by id when both sides carry one', function () {
    $variant = new CatalogVariant('v', 'V', null, null, options: [new SelectedOption('Color', 'Navy', 'c-1')]);

    expect($variant->matches([new SelectedOption('Color', 'Blue', 'c-1')]))->toBeTrue()
        ->and($variant->matches([new SelectedOption('Color', 'Navy', 'c-2')]))->toBeFalse()
        ->and($variant->matches([new SelectedOption('Color', 'Navy')]))->toBeTrue();
});
