<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RefactorCircus\Barker\Integrations\Showroom\ShowroomCatalogSource;
use RefactorCircus\Showroom\Domains\Attribute\Enums\AttributeType;
use RefactorCircus\Showroom\Domains\Attribute\Models\AttributeModel;
use RefactorCircus\Showroom\Domains\Attribute\Models\AttributeOptionModel;
use RefactorCircus\Showroom\Domains\Attribute\Services\Values;
use RefactorCircus\Showroom\Domains\Category\Models\CategoryModel;
use RefactorCircus\Showroom\Domains\ExternalId\Services\ExternalIds;
use RefactorCircus\Showroom\Domains\Family\Models\FamilyModel;
use RefactorCircus\Showroom\Domains\Family\Models\FamilyVariantModel;
use RefactorCircus\Showroom\Domains\Product\Models\ProductModel;
use RefactorCircus\Showroom\Domains\ProductModel\Models\ProductModelModel;

/**
 * Attribute values in Showroom's storage shape, every slot channel- and
 * locale-free.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, array<string, array<string, mixed>>>
 */
function integrationShowroomValues(array $values): array
{
    return array_map(fn (mixed $data): array => [Values::ALL_CHANNELS => [Values::ALL_LOCALES => $data]], $values);
}

/**
 * A small Showroom catalog:
 *
 * - `shirt`: a product model (family variant `by_color`, axis `color`)
 *   with SHIRT-RED and SHIRT-BLUE, both published, and SHIRT-GREEN,
 *   disabled;
 * - `mug`: the simple product MUG-1, published, in `home/kitchen`, priced
 *   in USD and EUR;
 * - `draft`: DRAFT-SHIRT, enabled but never published.
 *
 * @return array{shirt: ProductModelModel, red: ProductModel, blue: ProductModel, green: ProductModel, mug: ProductModel, draft: ProductModel}
 */
function integrationShowroomCatalog(): array
{
    config([
        'barker.showroom.enabled' => true,
        'barker.showroom.attributes.title' => 'name',
        'barker.showroom.attributes.description' => 'description',
        'barker.showroom.attributes.price' => 'price',
        'barker.showroom.attributes.compare_at_price' => 'msrp',
    ]);

    foreach (['name' => AttributeType::Text, 'description' => AttributeType::Textarea, 'price' => AttributeType::Price, 'msrp' => AttributeType::Price] as $code => $type) {
        AttributeModel::query()->create(['code' => $code, 'type' => $type, 'labels' => ['en' => ucfirst($code)]]);
    }

    $color = AttributeModel::query()->create(['code' => 'color', 'type' => AttributeType::Select, 'labels' => ['en' => 'Color']]);

    foreach (['red' => 'Red', 'blue' => 'Blue', 'green' => 'Green'] as $code => $label) {
        AttributeOptionModel::query()->create(['attribute_id' => $color->id, 'code' => $code, 'labels' => ['en' => $label]]);
    }

    $family = FamilyModel::query()->create(['code' => 'apparel']);
    $byColor = FamilyVariantModel::query()->create(['family_id' => $family->id, 'code' => 'by_color', 'levels' => 1]);
    $byColor->variantAttributes()->attach($color->id, ['level' => 1, 'is_axis' => true]);

    $shirt = ProductModelModel::query()->create([
        'code' => 'shirt',
        'family_variant_id' => $byColor->id,
        'values' => integrationShowroomValues(['name' => 'Classic Shirt', 'description' => '<p>Soft <b>cotton</b></p>']),
    ]);

    $variant = fn (string $identifier, string $color, ?array $price, bool $enabled = true, array $extra = []): ProductModel => ProductModel::query()->forceCreate([
        'identifier' => $identifier,
        'family_id' => $family->id,
        'parent_id' => $shirt->id,
        'enabled' => $enabled,
        'published_version' => 1,
        'values' => integrationShowroomValues(['color' => $color, ...($price === null ? [] : ['price' => $price]), ...$extra]),
    ]);

    $red = $variant('SHIRT-RED', 'red', [['amount' => '19.99', 'currency' => 'USD']], extra: ['msrp' => [['amount' => '25.00', 'currency' => 'USD']]]);
    $blue = $variant('SHIRT-BLUE', 'blue', [['amount' => '21.50', 'currency' => 'USD']]);
    $green = $variant('SHIRT-GREEN', 'green', [['amount' => '21.50', 'currency' => 'USD']], enabled: false);

    $home = CategoryModel::query()->create(['code' => 'home', 'path' => '/']);
    $home->forceFill(['path' => $home->pathUnder(null)])->save();
    $kitchen = CategoryModel::query()->create(['code' => 'kitchen', 'parent_id' => $home->id, 'path' => '/', 'depth' => 1]);
    $kitchen->forceFill(['path' => $kitchen->pathUnder($home)])->save();

    $mug = ProductModel::query()->forceCreate([
        'identifier' => 'MUG-1',
        'published_version' => 1,
        'values' => integrationShowroomValues([
            'name' => 'Coffee Mug',
            'price' => [['amount' => '9.50', 'currency' => 'USD'], ['amount' => '8.75', 'currency' => 'EUR']],
        ]),
    ]);
    $mug->categories()->attach($kitchen->id);

    $draft = ProductModel::query()->forceCreate([
        'identifier' => 'DRAFT-SHIRT',
        'values' => integrationShowroomValues(['name' => 'Draft Shirt', 'price' => [['amount' => '5.00', 'currency' => 'USD']]]),
    ]);

    return ['shirt' => $shirt, 'red' => $red, 'blue' => $blue, 'green' => $green, 'mug' => $mug, 'draft' => $draft];
}

function integrationShowroomSource(): ShowroomCatalogSource
{
    app()->forgetScopedInstances();

    $source = app(CatalogSource::class);

    expect($source)->toBeInstanceOf(ShowroomCatalogSource::class);

    return $source instanceof ShowroomCatalogSource ? $source : throw new LogicException('Showroom is not the catalog source.');
}

/**
 * @param  array<string, mixed>  $input
 * @return list<CatalogItem>
 */
function integrationShowroomSearch(array $input, int $page = 1, int $perPage = 10): array
{
    return integrationShowroomSource()->search(SearchCatalogData::from($input), $page, $perPage)->items;
}

it('collapses a product model into one item, its enabled variants keyed by the family variant axes', function () {
    $catalog = integrationShowroomCatalog();

    $items = integrationShowroomSearch(['query' => 'shirt']);

    expect($items)->toHaveCount(1);

    $item = $items[0];

    expect($item->id)->toBe($catalog['shirt']->id)
        ->and($item->title)->toBe('Classic Shirt')
        ->and($item->description)->toBe('Soft cotton')
        ->and($item->html)->toBe('<p>Soft <b>cotton</b></p>')
        ->and(array_map(fn (CatalogVariant $variant): string => $variant->id, $item->variants))->toBe([$catalog['blue']->id, $catalog['red']->id]);

    $red = $item->variant($catalog['red']->id);

    expect($red?->title)->toBe('Classic Shirt - Red')
        ->and($red?->sku)->toBe('SHIRT-RED')
        ->and($red?->price?->toArray())->toBe(['amount' => 1999, 'currency' => 'USD'])
        ->and($red?->compareAtPrice?->toArray())->toBe(['amount' => 2500, 'currency' => 'USD'])
        ->and($red?->options)->toEqual([new SelectedOption('Color', 'Red', 'red')])
        ->and($red?->purchasable?->is($catalog['red']))->toBeTrue()
        ->and($item->optionAxes()[0]->values)->toBe(['Blue', 'Red']);
});

it('maps a simple product to an item with one variant of its own id', function () {
    $catalog = integrationShowroomCatalog();

    $item = integrationShowroomSearch(['query' => 'mug'])[0] ?? null;

    expect($item?->id)->toBe($catalog['mug']->id)
        ->and($item?->title)->toBe('Coffee Mug')
        ->and($item?->handle)->toBe($catalog['mug']->slug)
        ->and($item?->categories)->toBe(['home', 'kitchen'])
        ->and($item?->variants)->toHaveCount(1)
        ->and($item?->variants[0]->id)->toBe($catalog['mug']->id)
        ->and($item?->variants[0]->sku)->toBe('MUG-1')
        ->and($item?->variants[0]->price?->toArray())->toBe(['amount' => 950, 'currency' => 'USD']);
});

it('reads the price in the configured currency when the product has one', function () {
    integrationShowroomCatalog();
    config(['barker.currency' => 'EUR']);

    expect(integrationShowroomSearch(['query' => 'mug'])[0]->variants[0]->price?->toArray())->toBe(['amount' => 875, 'currency' => 'EUR']);
});

it('serves published products only while published_only is on', function (bool $publishedOnly, bool $draftShown) {
    integrationShowroomCatalog();
    config(['barker.showroom.published_only' => $publishedOnly]);

    $titles = array_map(fn (CatalogItem $item): string => $item->title, integrationShowroomSearch(['query' => 'shirt']));

    expect(in_array('Draft Shirt', $titles, true))->toBe($draftShown)
        ->and($titles)->toContain('Classic Shirt');
})->with([
    'on' => [true, false],
    'off' => [false, true],
]);

it('narrows the search to a single requested category and its subtree', function () {
    $catalog = integrationShowroomCatalog();

    $items = integrationShowroomSearch(['filters' => ['categories' => ['home']]]);

    expect(array_map(fn (CatalogItem $item): string => $item->id, $items))->toBe([$catalog['mug']->id]);
});

it('pages the search and says whether another page exists', function () {
    integrationShowroomCatalog();
    $source = integrationShowroomSource();

    $first = $source->search(SearchCatalogData::from([]), 1, 2);
    $last = $source->search(SearchCatalogData::from([]), 2, 2);

    expect($first->hasMore)->toBeTrue()
        ->and($last->hasMore)->toBeFalse()
        ->and($last->items)->not->toBeEmpty();
});

it('resolves ids, SKUs and external ids, each with its match', function () {
    $catalog = integrationShowroomCatalog();
    config(['barker.showroom.external_source' => 'erp']);
    app(ExternalIds::class)->write($catalog['blue'], ['erp' => 'OLD-BLUE']);

    $inputs = [
        $catalog['shirt']->id,
        $catalog['red']->id,
        $catalog['mug']->id,
        'shirt-blue',
        'OLD-BLUE',
        $catalog['green']->id,
        'DRAFT-SHIRT',
        'NOPE',
    ];

    $resolved = integrationShowroomSource()->resolve($inputs);

    expect(array_keys($resolved))->toBe($inputs)
        ->and([$resolved[$catalog['shirt']->id]?->item->id, $resolved[$catalog['shirt']->id]?->variantId, $resolved[$catalog['shirt']->id]?->match])->toBe([$catalog['shirt']->id, null, ResolvedInput::FEATURED])
        ->and([$resolved[$catalog['red']->id]?->item->id, $resolved[$catalog['red']->id]?->variantId, $resolved[$catalog['red']->id]?->match])->toBe([$catalog['shirt']->id, $catalog['red']->id, ResolvedInput::EXACT])
        ->and([$resolved[$catalog['mug']->id]?->item->id, $resolved[$catalog['mug']->id]?->variantId, $resolved[$catalog['mug']->id]?->match])->toBe([$catalog['mug']->id, $catalog['mug']->id, ResolvedInput::EXACT])
        ->and([$resolved['shirt-blue']?->item->id, $resolved['shirt-blue']?->variantId, $resolved['shirt-blue']?->match])->toBe([$catalog['shirt']->id, $catalog['blue']->id, ResolvedInput::EXACT])
        ->and([$resolved['OLD-BLUE']?->item->id, $resolved['OLD-BLUE']?->variantId, $resolved['OLD-BLUE']?->match])->toBe([$catalog['shirt']->id, $catalog['blue']->id, ResolvedInput::ALIAS])
        ->and($resolved[$catalog['green']->id])->toBeNull()
        ->and($resolved['DRAFT-SHIRT'])->toBeNull()
        ->and($resolved['NOPE'])->toBeNull();
});

it('matches no alias without an external source', function () {
    $catalog = integrationShowroomCatalog();
    app(ExternalIds::class)->write($catalog['blue'], ['erp' => 'OLD-BLUE']);

    expect(integrationShowroomSource()->resolve(['OLD-BLUE']))->toBe(['OLD-BLUE' => null]);
});
