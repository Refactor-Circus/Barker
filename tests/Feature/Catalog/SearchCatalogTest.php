<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageVerifier;
use RefactorCircus\Barker\Protocol;
use RefactorCircus\Barker\Support\Base64Url;

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function catalogSearch(array $body, array $headers = []): TestResponse
{
    $response = catalogPost('catalog/search', $body, $headers);
    expectCatalogSchema($response, 'catalog/search');

    return $response;
}

/**
 * @return list<string>
 */
function searchedIds(TestResponse $response): array
{
    return array_column((array) $response->json('products'), 'id');
}

/**
 * @return list<string>
 */
function catalogMessageCodes(TestResponse $response): array
{
    return array_column((array) $response->json('messages'), 'code');
}

describe('input (AC 36)', function () {
    it('answers 400 invalid_request with the field path for invalid input', function (array $body, string $path) {
        fakeCatalog()->many(3);

        $response = catalogSearch($body);

        $response->assertStatus(400)
            ->assertJsonPath('messages.0.code', 'invalid_request')
            ->assertJsonPath('messages.0.severity', 'recoverable')
            ->assertJsonPath('messages.0.path', $path);
        expect(fakeCatalog()->searches)->toBe([]);
    })->with([
        'query over 1,024 characters' => [['query' => str_repeat('a', 1025)], '$.query'],
        'negative minimum price' => [['query' => 'a', 'filters' => ['price' => ['min' => -1]]], '$.filters.price.min'],
        'non-integer maximum price' => [['query' => 'a', 'filters' => ['price' => ['max' => 'ten']]], '$.filters.price.max'],
        'limit over page_size_max' => [['query' => 'a', 'pagination' => ['limit' => 51]], '$.pagination.limit'],
        'limit under 1' => [['query' => 'a', 'pagination' => ['limit' => 0]], '$.pagination.limit'],
        'cursor over 2,048 characters' => [['query' => 'a', 'pagination' => ['cursor' => str_repeat('a', 2049)]], '$.pagination.cursor'],
        'categories not a list' => [['query' => 'a', 'filters' => ['categories' => 'shoes']], '$.filters.categories'],
    ]);

    it('answers 400 when the search has neither a query nor a filter', function (array $body) {
        fakeCatalog()->many(3);

        catalogSearch($body)->assertStatus(400)->assertJsonPath('messages.0.code', 'invalid_request');
    })->with([
        'empty body' => [[]],
        'blank query' => [['query' => '   ']],
        'pagination only' => [['pagination' => ['limit' => 5]]],
    ]);

    it('accepts a filter-only browse and ignores unknown fields', function () {
        fakeCatalog()->product('p1', categories: ['Shoes']);

        catalogSearch(['filters' => ['categories' => ['Shoes']], 'mystery' => true, 'signals' => ['dev.ucp.buyer_ip' => '203.0.113.9'], 'attribution' => ['source' => 'agent-test'], 'context' => ['currency' => 'USD']])
            ->assertOk()
            ->assertJsonPath('products.0.id', 'p1');
    });

    it('reads ten rows a page by default and the requested limit otherwise', function () {
        fakeCatalog()->many(30);

        catalogSearch(['query' => 'item'])->assertOk()->assertJsonCount(10, 'products');
        catalogSearch(['query' => 'item', 'pagination' => ['limit' => 4]])->assertOk()->assertJsonCount(4, 'products');

        expect(array_column(fakeCatalog()->searches, 'per_page'))->toBe([10, 4]);
    });
});

describe('response (AC 37, 42)', function () {
    it('answers products with the negotiated ucp and pagination', function () {
        fakeCatalog()->product('p1', title: 'Trail Boots', price: 12000, description: 'Waterproof boots.', url: 'https://shop.test/p/trail-boots', handle: 'trail-boots', tags: ['outdoor'], categories: ['Shoes'], image: 'https://cdn.shop.test/boots.jpg', sku: 'TB-1');

        catalogSearch(['query' => 'boots'])
            ->assertOk()
            ->assertJsonPath('ucp', ['version' => Protocol::VERSION, 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]])
            ->assertJsonPath('pagination', ['has_next_page' => false])
            ->assertJsonPath('products.0.id', 'p1')
            ->assertJsonPath('products.0.handle', 'trail-boots')
            ->assertJsonPath('products.0.url', 'https://shop.test/p/trail-boots')
            ->assertJsonPath('products.0.description', ['plain' => 'Waterproof boots.'])
            ->assertJsonPath('products.0.categories', [['value' => 'Shoes', 'taxonomy' => 'merchant']])
            ->assertJsonPath('products.0.media', [['type' => 'image', 'url' => 'https://cdn.shop.test/boots.jpg', 'alt_text' => 'Trail Boots']])
            ->assertJsonPath('products.0.tags', ['outdoor'])
            ->assertJsonPath('products.0.price_range', ['min' => ['amount' => 12000, 'currency' => 'USD'], 'max' => ['amount' => 12000, 'currency' => 'USD']])
            ->assertJsonPath('products.0.variants.0.sku', 'TB-1')
            ->assertJsonPath('products.0.variants.0.price', ['amount' => 12000, 'currency' => 'USD']);
    });

    it('answers an empty result with no products and no messages', function () {
        fakeCatalog()->product('p1', title: 'Boots');

        $response = catalogSearch(['query' => 'kettle'])->assertOk();

        expect($response->json())->toBe([
            'ucp' => ['version' => Protocol::VERSION, 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]],
            'products' => [],
            'pagination' => ['has_next_page' => false],
        ]);
    });

    it('falls back to the title for the description and takes the taxonomy from config', function () {
        config(['barker.catalog.taxonomy' => 'google_product_category']);
        fakeCatalog()->product('p1', title: 'Boots', categories: ['187']);

        catalogSearch(['query' => 'boots'])
            ->assertJsonPath('products.0.description', ['plain' => 'Boots'])
            ->assertJsonPath('products.0.variants.0.description', ['plain' => 'Boots'])
            ->assertJsonPath('products.0.categories', [['value' => '187', 'taxonomy' => 'google_product_category']]);
    });

    it('computes price and list price ranges over the presented variants', function () {
        fakeCatalog()->product('p1', title: 'Shirt', variants: [
            ['id' => 's', 'price' => 1500, 'compare_at' => 2000, 'options' => ['Size' => 'S']],
            ['id' => 'm', 'price' => 1800, 'options' => ['Size' => 'M']],
            ['id' => 'l', 'price' => null, 'options' => ['Size' => 'L']],
        ]);

        catalogSearch(['query' => 'shirt'])
            ->assertJsonPath('products.0.price_range', ['min' => ['amount' => 1500, 'currency' => 'USD'], 'max' => ['amount' => 1800, 'currency' => 'USD']])
            ->assertJsonPath('products.0.list_price_range', ['min' => ['amount' => 1800, 'currency' => 'USD'], 'max' => ['amount' => 2000, 'currency' => 'USD']])
            ->assertJsonPath('products.0.variants.0.list_price', ['amount' => 2000, 'currency' => 'USD'])
            ->assertJsonPath('products.0.options', [['name' => 'Size', 'values' => [['label' => 'S'], ['label' => 'M'], ['label' => 'L']]]])
            ->assertJsonCount(2, 'products.0.variants');
    });

    it('sends private, no-cache with Vary for a public caller (AC 52)', function () {
        fakeCatalog()->product('p1', title: 'Boots');

        $response = catalogSearch(['query' => 'boots']);

        expect(array_map('trim', explode(',', (string) $response->headers->get('Cache-Control'))))->toEqualCanonicalizing(['private', 'no-cache'])
            ->and($response->headers->get('Vary'))->toBe('Authorization, UCP-Agent');
    });
});

describe('read-ahead (AC 38, 43)', function () {
    it('fills the page from later source pages when rows are hidden, naming the first unused row', function () {
        fakeCatalog()->many(9);
        hideProducts(['p2', 'p3']);

        $first = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]])->assertOk();

        expect(searchedIds($first))->toBe(['p1', 'p4', 'p5'])
            ->and(array_column(fakeCatalog()->searches, 'page'))->toBe([1, 2])
            ->and($first->json('pagination.has_next_page'))->toBeTrue();

        $second = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3, 'cursor' => $first->json('pagination.cursor')]]);

        expect(searchedIds($second))->toBe(['p6', 'p7', 'p8']);
    });

    it('never reveals a hidden product', function () {
        fakeCatalog()->product('p1', title: 'Boots')->product('p2', title: 'Boots Secret');
        hideProducts(['p2']);

        $response = catalogSearch(['query' => 'boots']);

        expect(searchedIds($response))->toBe(['p1'])
            ->and((string) $response->getContent())->not->toContain('p2');
    });

    it('stops at a short source page without a cursor', function () {
        fakeCatalog()->many(5);
        hideProducts(['p1']);

        catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]])
            ->assertJsonPath('pagination', ['has_next_page' => true, 'cursor' => catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]])->json('pagination.cursor')]);

        $last = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 10]]);

        expect(searchedIds($last))->toBe(['p2', 'p3', 'p4', 'p5'])
            ->and($last->json('pagination'))->toBe(['has_next_page' => false]);
    });

    it('stops after read_ahead.max_pages with a cursor to the next source page', function () {
        config(['barker.search.read_ahead.max_pages' => 2]);
        fakeCatalog()->many(12);
        hideProducts(['p1', 'p2', 'p3', 'p4', 'p5']);

        $response = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]]);

        expect(searchedIds($response))->toBe(['p6'])
            ->and(fakeCatalog()->searches)->toHaveCount(2)
            ->and($response->json('pagination.has_next_page'))->toBeTrue();

        $next = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3, 'cursor' => $response->json('pagination.cursor')]]);

        expect(searchedIds($next))->toBe(['p7', 'p8', 'p9']);
    });

    it('stops after read_ahead.max_seconds', function () {
        config(['barker.search.read_ahead.max_seconds' => 0]);
        fakeCatalog()->many(9);
        hideProducts(['p1', 'p2']);

        $response = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]]);

        expect(searchedIds($response))->toBe(['p3'])
            ->and(fakeCatalog()->searches)->toHaveCount(1)
            ->and($response->json('pagination.has_next_page'))->toBeTrue();
    });

    it('reads one source page when read-ahead is off', function () {
        config(['barker.search.read_ahead.enabled' => false]);
        fakeCatalog()->many(9);
        hideProducts(['p1']);

        $response = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]]);

        expect(searchedIds($response))->toBe(['p2', 'p3'])
            ->and(fakeCatalog()->searches)->toHaveCount(1);
    });

    it('issues no cursor past search.max_page', function () {
        config(['barker.search.max_page' => 2]);
        fakeCatalog()->many(9);

        $first = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]]);
        $second = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3, 'cursor' => $first->json('pagination.cursor')]]);

        expect(searchedIds($second))->toBe(['p4', 'p5', 'p6'])
            ->and($second->json('pagination'))->toBe(['has_next_page' => false]);
    });
});

describe('cursor (AC 39)', function () {
    beforeEach(fn () => fakeCatalog()->many(9, price: 1000)->product('x1', title: 'Item cheap', price: 100));

    it('accepts the same cursor when the filter keys come in another order', function () {
        $filters = ['categories' => [], 'price' => ['min' => 500, 'max' => 5000]];
        $first = catalogSearch(['query' => 'item', 'filters' => $filters, 'context' => ['currency' => 'USD'], 'pagination' => ['limit' => 3]]);

        $reordered = ['price' => ['max' => 5000, 'min' => 500], 'categories' => []];

        catalogSearch(['query' => 'item', 'filters' => $reordered, 'context' => ['currency' => 'USD'], 'pagination' => ['limit' => 3, 'cursor' => $first->json('pagination.cursor')]])
            ->assertOk()
            ->assertJsonPath('products.0.id', 'p4');
    });

    it('refuses a cursor from another search with 400 invalid_cursor', function (array $change) {
        $first = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]]);
        $body = array_replace_recursive(['query' => 'item', 'pagination' => ['limit' => 3, 'cursor' => $first->json('pagination.cursor')]], $change);

        catalogSearch($body)->assertStatus(400)
            ->assertJsonPath('messages.0.code', 'invalid_cursor')
            ->assertJsonPath('messages.0.path', '$.pagination.cursor');
    })->with([
        'another query' => [['query' => 'items']],
        'another limit' => [['pagination' => ['limit' => 4]]],
        'another currency' => [['context' => ['currency' => 'EUR']]],
        'another filter' => [['filters' => ['categories' => ['Shoes']]]],
    ]);

    it('refuses a tampered, foreign or out-of-range cursor', function (Closure $cursor) {
        $first = catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3]]);
        $payload = json_decode((string) Base64Url::decode((string) $first->json('pagination.cursor')), true);

        catalogSearch(['query' => 'item', 'pagination' => ['limit' => 3, 'cursor' => $cursor($payload)]])
            ->assertStatus(400)
            ->assertJsonPath('messages.0.code', 'invalid_cursor');
    })->with([
        'garbage' => [fn (array $payload): string => 'not-a-cursor!'],
        'a changed page' => [fn (array $payload): string => Base64Url::encode((string) json_encode([...$payload, 'page' => 3]))],
        'a changed offset' => [fn (array $payload): string => Base64Url::encode((string) json_encode([...$payload, 'offset' => 1]))],
        'another version' => [fn (array $payload): string => Base64Url::encode((string) json_encode([...$payload, 'v' => 2]))],
        'no signature' => [fn (array $payload): string => Base64Url::encode((string) json_encode(array_diff_key($payload, ['sig' => true])))],
    ]);
});

describe('filters (AC 51)', function () {
    beforeEach(function () {
        fakeCatalog()
            ->product('boots', title: 'Item boots', price: 12000, categories: ['Shoes'])
            ->product('socks', title: 'Item socks', price: 900, categories: ['Socks', 'Accessories'])
            ->product('hat', title: 'Item hat', price: 2500, categories: ['Hats']);
    });

    it('matches any requested category', function () {
        expect(searchedIds(catalogSearch(['query' => 'item', 'filters' => ['categories' => ['Shoes', 'Accessories']]])))->toBe(['boots', 'socks']);
    });

    it('compares the presented price in context.currency', function () {
        $response = catalogSearch(['query' => 'item', 'filters' => ['price' => ['min' => 1000, 'max' => 13000]], 'context' => ['currency' => 'USD']]);

        expect(searchedIds($response))->toBe(['boots', 'hat'])
            ->and(catalogMessageCodes($response))->not->toContain('filter_currency_assumed');
    });

    it('assumes the default currency with an info message when context.currency is absent', function () {
        $response = catalogSearch(['query' => 'item', 'filters' => ['price' => ['max' => 1000]]]);

        expect(searchedIds($response))->toBe(['socks'])
            ->and($response->json('messages.0'))->toMatchArray(['type' => 'info', 'code' => 'filter_currency_assumed', 'path' => '$.filters.price']);
    });

    it('skips the price filter with a warning for a currency it does not price in', function () {
        $response = catalogSearch(['query' => 'item', 'filters' => ['price' => ['max' => 1000]], 'context' => ['currency' => 'EUR']]);

        expect(searchedIds($response))->toBe(['boots', 'socks', 'hat'])
            ->and($response->json('messages.0'))->toMatchArray(['type' => 'warning', 'code' => 'filter_ignored', 'path' => '$.filters.price']);
    });

    it('applies the price filter after pricing, to account prices for a linked buyer', function () {
        fakePrices(['boots-v1' => 800, 'socks-v1' => 900, 'hat-v1' => 2500]);

        $response = catalogSearch(['query' => 'item', 'filters' => ['price' => ['max' => 1000]], 'context' => ['currency' => 'USD']], catalogBuyerHeaders());

        expect(searchedIds($response))->toBe(['boots', 'socks']);
    });
});

describe('failures', function () {
    it('answers 503 catalog_unavailable with Retry-After when the source fails (AC 47)', function () {
        fakeCatalog()->failWith(new RuntimeException('search cluster down'));

        $response = catalogSearch(['query' => 'boots']);

        $response->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('messages.0.code', 'catalog_unavailable');
        expect((string) $response->getContent())->not->toContain('cluster');
    });
});

it('signs the response when signatures.responses lists search_catalog', function () {
    config([
        'barker.signing.keys' => [['pem' => testSigningKeyPem(), 'status' => 'active']],
        'barker.signatures.responses' => ['search_catalog'],
    ]);
    fakeCatalog()->product('p1', title: 'Boots');

    $response = catalogSearch(['query' => 'boots']);

    $response->assertOk()->assertHeader('Content-Digest')->assertHeader('Signature');
    expect((string) $response->headers->get('Signature-Input'))->toContain('"@status"')
        ->and(app(HttpMessageVerifier::class)->verifyResponse($response->baseResponse, [publicJwkFor(testSigningKeyPem())])->verified)->toBeTrue();
});

it('leaves the response unsigned by default', function () {
    fakeCatalog()->product('p1', title: 'Boots');

    expect(catalogSearch(['query' => 'boots'])->headers->has('Signature'))->toBeFalse();
});
