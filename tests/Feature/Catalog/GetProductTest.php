<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Protocol;

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function catalogProduct(array $body, array $headers = []): TestResponse
{
    $response = catalogPost('catalog/product', $body, $headers);
    expectCatalogSchema($response, 'catalog/product');

    return $response;
}

/**
 * @return list<string>
 */
function productVariantIds(TestResponse $response): array
{
    return array_column((array) $response->json('product.variants'), 'id');
}

/**
 * @return array<string, array<string, array{exists: bool, available: bool}>>
 */
function optionSignals(TestResponse $response): array
{
    $signals = [];

    foreach ((array) $response->json('product.options') as $option) {
        foreach ($option['values'] as $value) {
            $signals[$option['name']][$value['label']] = ['exists' => $value['exists'], 'available' => $value['available']];
        }
    }

    return $signals;
}

beforeEach(function () {
    fakeCatalog()->product('runner', title: 'Runner', options: ['Color' => ['Blue', 'Red', 'Green'], 'Size' => ['8', '10', '12']], variants: [
        ['id' => 'blu-8', 'price' => 12000, 'options' => ['Color' => 'Blue', 'Size' => '8']],
        ['id' => 'blu-10', 'price' => 12000, 'options' => ['Color' => 'Blue', 'Size' => '10']],
        ['id' => 'blu-12', 'price' => 15000, 'options' => ['Color' => 'Blue', 'Size' => '12']],
        ['id' => 'red-8', 'price' => 12000, 'options' => ['Color' => 'Red', 'Size' => '8']],
        ['id' => 'grn-10', 'price' => null, 'options' => ['Color' => 'Green', 'Size' => '10']],
    ]);
});

it('returns the featured variant first plus the matching variants for a product id (AC 41)', function () {
    $response = catalogProduct(['id' => 'runner'])->assertOk();

    expect(productVariantIds($response))->toBe(['blu-8', 'blu-10', 'blu-12', 'red-8'])
        ->and($response->json('product.selected'))->toBe([['name' => 'Color', 'label' => 'Blue'], ['name' => 'Size', 'label' => '8']])
        ->and($response->json('ucp.capabilities'))->toBe(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]]);
});

it('narrows the variants to the selection and signals availability relative to it', function () {
    $response = catalogProduct(['id' => 'runner', 'selected' => [['name' => 'Color', 'label' => 'Blue']]])->assertOk();

    expect(productVariantIds($response))->toBe(['blu-8', 'blu-10', 'blu-12'])
        ->and($response->json('product.selected'))->toBe([['name' => 'Color', 'label' => 'Blue']])
        ->and(optionSignals($response))->toBe([
            'Color' => [
                'Blue' => ['exists' => true, 'available' => true],
                'Red' => ['exists' => true, 'available' => true],
                'Green' => ['exists' => true, 'available' => false],
            ],
            'Size' => [
                '8' => ['exists' => true, 'available' => true],
                '10' => ['exists' => true, 'available' => true],
                '12' => ['exists' => true, 'available' => true],
            ],
        ]);
});

it('marks values that do not exist with the selection', function () {
    $response = catalogProduct(['id' => 'runner', 'selected' => [['name' => 'Color', 'label' => 'Red']]]);

    expect(optionSignals($response)['Size'])->toBe([
        '8' => ['exists' => true, 'available' => true],
        '10' => ['exists' => false, 'available' => false],
        '12' => ['exists' => false, 'available' => false],
    ]);
});

it('puts a requested variant first and lets its options override selected', function () {
    $response = catalogProduct(['id' => 'red-8', 'selected' => [['name' => 'Color', 'label' => 'Blue']]])->assertOk();

    expect(productVariantIds($response))->toBe(['red-8'])
        ->and($response->json('product.id'))->toBe('runner')
        ->and($response->json('product.selected'))->toBe([['name' => 'Color', 'label' => 'Red'], ['name' => 'Size', 'label' => '8']]);
});

it('relaxes the selection from the end of preferences', function (array $preferences, array $selected, array $expected, array $variants) {
    $response = catalogProduct(['id' => 'runner', 'selected' => $selected, 'preferences' => $preferences])->assertOk();

    expect($response->json('product.selected'))->toBe($expected)
        ->and(productVariantIds($response))->toBe($variants);
})->with([
    'keeps Color, drops Size' => [
        ['Color', 'Size'],
        [['name' => 'Color', 'label' => 'Red'], ['name' => 'Size', 'label' => '12']],
        [['name' => 'Color', 'label' => 'Red']],
        ['red-8'],
    ],
    'keeps Size, drops Color' => [
        ['Size', 'Color'],
        [['name' => 'Color', 'label' => 'Red'], ['name' => 'Size', 'label' => '12']],
        [['name' => 'Size', 'label' => '12']],
        ['blu-12'],
    ],
    'no preferences: drops in reverse request order' => [
        [],
        [['name' => 'Size', 'label' => '12'], ['name' => 'Color', 'label' => 'Red']],
        [['name' => 'Size', 'label' => '12']],
        ['blu-12'],
    ],
    'an unlisted option drops before the listed ones' => [
        ['Size'],
        [['name' => 'Size', 'label' => '12'], ['name' => 'Color', 'label' => 'Red']],
        [['name' => 'Size', 'label' => '12']],
        ['blu-12'],
    ],
]);

it('answers a selection nothing priced matches with the featured variant\'s options', function () {
    $response = catalogProduct(['id' => 'runner', 'selected' => [['name' => 'Color', 'label' => 'Green']]])->assertOk();

    expect($response->json('product.selected'))->toBe([['name' => 'Color', 'label' => 'Blue'], ['name' => 'Size', 'label' => '8']])
        ->and(productVariantIds($response)[0])->toBe('blu-8');
});

it('signals a linked buyer\'s out-of-stock variant as existing but unavailable', function () {
    fakePrices(['blu-8' => 11000, 'blu-10' => 11000, 'blu-12' => 14000, 'red-8' => 11000]);
    fakeAvailability([
        'blu-8' => true,
        'blu-10' => new ItemAvailability(false, ItemAvailability::OUT_OF_STOCK),
        'blu-12' => new ItemAvailability(true, ItemAvailability::BACKORDER),
    ]);

    $response = catalogProduct(['id' => 'runner', 'selected' => [['name' => 'Color', 'label' => 'Blue']]], catalogBuyerHeaders())->assertOk();

    expect(optionSignals($response)['Size']['10'])->toBe(['exists' => true, 'available' => false])
        ->and($response->json('product.variants.1.availability'))->toBe(['available' => false, 'status' => 'out_of_stock'])
        ->and($response->json('product.variants.2.availability'))->toBe(['available' => true, 'status' => 'backorder']);
});

it('applies filters after option selection', function () {
    $response = catalogProduct([
        'id' => 'runner',
        'selected' => [['name' => 'Color', 'label' => 'Blue']],
        'filters' => ['price' => ['max' => 12000]],
        'context' => ['currency' => 'USD'],
    ])->assertOk();

    expect(productVariantIds($response))->toBe(['blu-8', 'blu-10']);
});

it('answers 200 with an unrecoverable not_found error for an unknown, hidden or filtered-out id', function (Closure $arrange, array $body) {
    $arrange();

    $response = catalogProduct($body)->assertOk();

    expect($response->json('ucp.status'))->toBe('error')
        ->and($response->json('ucp.capabilities'))->toBe(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]])
        ->and($response->json('messages.0'))->toMatchArray(['type' => 'error', 'code' => 'not_found', 'severity' => 'unrecoverable'])
        ->and($response->json())->not->toHaveKey('product');
})->with([
    'unknown' => [fn () => null, ['id' => 'nope']],
    'hidden' => [fn () => hideProducts(['runner']), ['id' => 'runner']],
    'filtered out' => [fn () => null, ['id' => 'runner', 'filters' => ['categories' => ['Hats']]]],
]);

it('answers 200 with a pricing_unavailable error for a product with no price for the caller', function () {
    fakeCatalog()->product('quote-only', title: 'Quote only', price: null);

    $response = catalogProduct(['id' => 'quote-only'])->assertOk();

    expect($response->json('ucp.status'))->toBe('error')
        ->and($response->json('messages.0'))->toMatchArray(['type' => 'error', 'code' => 'pricing_unavailable'])
        ->and($response->json('continue_url'))->toBe('https://shop.test');
});

it('validates the selection', function (array $body, string $path) {
    catalogProduct($body)->assertStatus(400)
        ->assertJsonPath('messages.0.code', 'invalid_request')
        ->assertJsonPath('messages.0.path', $path);
})->with([
    'missing id' => [[], '$.id'],
    'an option named twice' => [['id' => 'runner', 'selected' => [['name' => 'Color', 'label' => 'Blue'], ['name' => 'Color', 'label' => 'Red']]], '$.selected[0].name'],
    'a selection without a label' => [['id' => 'runner', 'selected' => [['name' => 'Color']]], '$.selected[0].label'],
    'a non-string preference' => [['id' => 'runner', 'preferences' => [['Color']]], '$.preferences[0]'],
]);

it('omits selected for a product without options', function () {
    fakeCatalog()->product('mug', title: 'Mug', price: 900);

    expect(catalogProduct(['id' => 'mug'])->json('product'))->not->toHaveKey('selected')->not->toHaveKey('options');
});
