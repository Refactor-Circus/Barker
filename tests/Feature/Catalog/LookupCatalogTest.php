<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function catalogLookup(array $body, array $headers = []): TestResponse
{
    $response = catalogPost('catalog/lookup', $body, $headers);
    expectCatalogSchema($response, 'catalog/lookup');

    return $response;
}

beforeEach(function () {
    fakeCatalog()
        ->product('shirt', title: 'Shirt', variants: [
            ['id' => 'shirt-s', 'price' => 1500, 'sku' => 'SH-S', 'options' => ['Size' => 'S']],
            ['id' => 'shirt-m', 'price' => 1600, 'sku' => 'SH-M', 'options' => ['Size' => 'M']],
        ])
        ->product('mug', title: 'Mug', price: 900, sku: 'MUG-1', categories: ['Kitchen'])
        ->alias('OLD-MUG', 'mug', 'mug-v1');
});

it('answers 400 request_too_large past limits.lookup_ids before calling any dependency (AC 40)', function () {
    $prices = fakePrices();
    $buyers = fakeBuyer();

    $response = catalogLookup(['ids' => array_map(fn (int $n): string => 'id-'.$n, range(1, 11))]);

    $response->assertStatus(400)
        ->assertJsonPath('messages.0.code', 'request_too_large')
        ->assertJsonPath('messages.0.path', '$.ids');
    expect(fakeCatalog()->resolves)->toBe([])
        ->and($prices->calls)->toBe([])
        ->and($buyers->calls)->toBe(0);
});

it('counts the distinct ids against the cap', function () {
    catalogLookup(['ids' => array_fill(0, 12, 'mug')])->assertOk()->assertJsonCount(1, 'products');
});

it('validates the ids', function (array $body, string $path) {
    catalogLookup($body)->assertStatus(400)
        ->assertJsonPath('messages.0.code', 'invalid_request')
        ->assertJsonPath('messages.0.path', $path);
})->with([
    'no ids' => [['ids' => []], '$.ids'],
    'missing ids' => [[], '$.ids'],
    'an id over 255 characters' => [['ids' => [str_repeat('x', 256)]], '$.ids[0]'],
    'a non-string id' => [['ids' => [['nested']]], '$.ids[0]'],
]);

it('resolves every id in one call, deduplicated', function () {
    catalogLookup(['ids' => ['mug', 'shirt', 'mug', 'SH-M']])->assertOk();

    expect(fakeCatalog()->resolves)->toBe([['mug', 'shirt', 'SH-M']]);
});

it('correlates each variant with the inputs that matched it', function () {
    $response = catalogLookup(['ids' => ['shirt', 'shirt-m', 'sh-s', 'OLD-MUG']])->assertOk();

    expect($response->json('products'))->toHaveCount(2)
        ->and($response->json('products.0.id'))->toBe('shirt')
        ->and(array_column($response->json('products.0.variants'), 'id'))->toBe(['shirt-s', 'shirt-m'])
        ->and($response->json('products.0.variants.0.inputs'))->toBe([['id' => 'shirt', 'match' => 'featured'], ['id' => 'sh-s', 'match' => 'exact']])
        ->and($response->json('products.0.variants.1.inputs'))->toBe([['id' => 'shirt-m', 'match' => 'exact']])
        ->and($response->json('products.1.id'))->toBe('mug')
        ->and($response->json('products.1.variants.0.inputs'))->toBe([['id' => 'OLD-MUG', 'match' => 'alias']]);
});

it('returns only the featured variant for a product id', function () {
    catalogLookup(['ids' => ['shirt']])
        ->assertJsonCount(1, 'products.0.variants')
        ->assertJsonPath('products.0.variants.0.id', 'shirt-s')
        ->assertJsonPath('products.0.variants.0.inputs', [['id' => 'shirt', 'match' => 'featured']]);
});

it('adds an info not_found per unknown id, with the id as content, and answers 200 without pagination', function () {
    $response = catalogLookup(['ids' => ['nope', 'mug', 'gone']])->assertOk();

    expect($response->json('messages.0'))->toBe(['type' => 'info', 'code' => 'not_found', 'content' => 'nope'])
        ->and($response->json('messages.1'))->toBe(['type' => 'info', 'code' => 'not_found', 'content' => 'gone'])
        ->and($response->json())->not->toHaveKey('pagination');
});

it('answers an all-unknown lookup with no products', function () {
    catalogLookup(['ids' => ['nope']])->assertOk()->assertJsonPath('products', []);
});

it('adds nothing for a hidden product (AC 43)', function () {
    hideProducts(['mug']);

    $response = catalogLookup(['ids' => ['mug', 'MUG-1', 'shirt']])->assertOk();

    expect(array_column($response->json('products'), 'id'))->toBe(['shirt'])
        ->and(array_column((array) $response->json('messages'), 'code'))->not->toContain('not_found')
        ->and((string) $response->getContent())->not->toContain('MUG');
});

it('applies filters after resolution, dropping products without a message', function () {
    $response = catalogLookup(['ids' => ['mug', 'shirt'], 'filters' => ['categories' => ['Kitchen']]])->assertOk();

    expect(array_column($response->json('products'), 'id'))->toBe(['mug'])
        ->and(array_column((array) $response->json('messages'), 'code'))->not->toContain('not_found');
});

it('filters variants by price after resolution', function () {
    $response = catalogLookup(['ids' => ['shirt-s', 'shirt-m'], 'filters' => ['price' => ['min' => 1550]], 'context' => ['currency' => 'USD']]);

    expect(array_column($response->json('products.0.variants'), 'id'))->toBe(['shirt-m']);
});

it('answers 503 catalog_unavailable when resolution fails', function () {
    fakeCatalog()->failWith(new RuntimeException('down'));

    catalogLookup(['ids' => ['mug']])->assertStatus(503)->assertJsonPath('messages.0.code', 'catalog_unavailable');
});
