<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ConfigurationQuestion;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Domains\Catalog\Data\LocationStock;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Barker\Exceptions\InvalidExtensionException;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;

const PRICING_NS = 'test.shop';

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function pricedPost(string $operationPath, array $body, array $headers = []): TestResponse
{
    $response = catalogPost($operationPath, $body, $headers);
    expectCatalogSchema($response, $operationPath);

    return $response;
}

/**
 * @return list<array<string, mixed>>
 */
function messagesWithCode(TestResponse $response, string $code): array
{
    return array_values(array_filter((array) $response->json('messages'), fn (array $message): bool => ($message['code'] ?? null) === $code));
}

/**
 * Tag a product extension for this test.
 */
function tagProductExtension(ProductExtension $extension): void
{
    app()->instance($extension::class, $extension);
    app()->tag([$extension::class], ProductExtension::TAG);
}

beforeEach(function () {
    fakeCatalog()
        ->product('boots', title: 'Boots', price: 12000, compareAt: 15000, updatedAt: CarbonImmutable::parse('2026-12-01T10:00:00Z'))
        ->product('socks', title: 'Socks', price: 900);
});

describe('a public caller (AC 44)', function () {
    it('gets public prices, compare-at list prices and the public pricing block', function () {
        $response = pricedPost('catalog/search', ['query' => 'boots'])->assertOk();

        expect($response->json('products.0.variants.0.price'))->toBe(['amount' => 12000, 'currency' => 'USD'])
            ->and($response->json('products.0.variants.0.list_price'))->toBe(['amount' => 15000, 'currency' => 'USD'])
            ->and($response->json('products.0.variants.0.metadata')[PRICING_NS.'.pricing'])->toMatchArray([
                'basis' => 'public',
                'source' => 'catalog',
                'source_updated_at' => '2026-12-01T10:00:00Z',
                'requires_revalidation' => true,
            ])
            ->and($response->json('products.0.variants.0.metadata')[PRICING_NS.'.pricing']['observed_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    });

    it('omits the pricing block while extensions.pricing is off', function () {
        config(['barker.extensions.pricing.enabled' => false]);

        expect(pricedPost('catalog/search', ['query' => 'boots'])->json('products.0.variants.0'))->not->toHaveKey('metadata');
    });

    it('adds one identity_optional info message while identity linking is advertised', function () {
        $response = pricedPost('catalog/search', ['query' => 'o']);

        expect(messagesWithCode($response, 'identity_optional'))->toHaveCount(1)
            ->and(messagesWithCode($response, 'identity_optional')[0]['type'])->toBe('info');
    });

    it('leaves identity_optional out when linking is off or the message is switched off', function (string $key) {
        config([$key => false]);

        expect(messagesWithCode(pricedPost('catalog/search', ['query' => 'boots']), 'identity_optional'))->toBe([]);
    })->with(['barker.identity_linking.enabled', 'barker.identity.optional_message']);

    it('discloses public prices per priced variant with one policy when the disclosure is on', function () {
        config(['barker.catalog.public_price_disclosure.enabled' => true]);
        $type = PRICING_NS.'.policy.public_pricing';

        $response = pricedPost('catalog/search', ['query' => 'o'])->assertOk();
        $warnings = messagesWithCode($response, $type);

        expect($warnings)->toHaveCount(2)
            ->and($warnings[0])->toMatchArray(['type' => 'warning', 'presentation' => 'disclosure', 'path' => '$.products[0].variants[0]'])
            ->and($warnings[1]['path'])->toBe('$.products[1].variants[0]')
            ->and($response->json('policies'))->toHaveCount(1)
            ->and($response->json('policies.0.type'))->toBe($type)
            ->and($response->json('policies.0.applies_to'))->toBe(['$.products[0].variants[0]', '$.products[1].variants[0]'])
            ->and($response->json('policies.0.description.plain'))->toBe($warnings[0]['content']);
    });

    it('uses the configured disclosure policy and description', function () {
        config(['barker.catalog.public_price_disclosure' => ['enabled' => true, 'policy' => 'list_price', 'description' => 'Prices shown are list prices.']]);

        $response = pricedPost('catalog/product', ['id' => 'boots']);

        expect($response->json('policies.0'))->toBe([
            'type' => PRICING_NS.'.policy.list_price',
            'description' => ['plain' => 'Prices shown are list prices.'],
            'applies_to' => ['$.product.variants[0]'],
        ]);
    });
});

describe('unpriced items (AC 45)', function () {
    it('offers an item without a price through resolve_pricing with a warning instead of presenting it', function () {
        fakeCatalog()->product('quote', title: 'Boots quote only', price: null);

        $response = pricedPost('catalog/search', ['query' => 'boots'])->assertOk();

        expect(array_column($response->json('products'), 'id'))->toBe(['boots'])
            ->and($response->json('actions'))->toBe([PRICING_NS.'.resolve_pricing' => [
                ['id' => 'quote', 'config' => ['product_id' => 'quote', 'reason' => 'public_price_unavailable']],
            ]])
            ->and(messagesWithCode($response, 'pricing_unavailable')[0])->toMatchArray([
                'type' => 'warning',
                'path' => "$.actions['".PRICING_NS.".resolve_pricing'][0]",
            ]);
    });

    it('treats a zero price as unpriced unless the variant is free', function () {
        fakeCatalog()->product('sample', title: 'Sample', price: 0)->product('gift', title: 'Gift sample', price: 0, free: true);

        $response = pricedPost('catalog/lookup', ['ids' => ['sample', 'gift']])->assertOk();

        expect(array_column($response->json('products'), 'id'))->toBe(['gift'])
            ->and($response->json('products.0.variants.0.price'))->toBe(['amount' => 0, 'currency' => 'USD'])
            ->and(array_column($response->json('actions')[PRICING_NS.'.resolve_pricing'], 'id'))->toBe(['sample']);
    });

    it('lists each unpriced product once', function () {
        fakeCatalog()->product('quote', title: 'Quote', variants: [['id' => 'q1', 'price' => null, 'sku' => 'Q-1'], ['id' => 'q2', 'price' => null]]);

        $response = pricedPost('catalog/lookup', ['ids' => ['quote', 'q1', 'Q-1', 'q2']]);

        expect($response->json('actions')[PRICING_NS.'.resolve_pricing'])->toHaveCount(1);
    });

    it('gives account_price_unavailable when the provider has no price for a linked buyer', function () {
        fakePrices(['boots-v1' => 10000]);

        $response = pricedPost('catalog/search', ['query' => 'o'], catalogBuyerHeaders())->assertOk();

        expect(array_column($response->json('products'), 'id'))->toBe(['boots'])
            ->and($response->json('actions')[PRICING_NS.'.resolve_pricing'][0]['config'])->toBe(['product_id' => 'socks', 'reason' => 'account_price_unavailable']);
    });
});

describe('a linked buyer (AC 46, 52)', function () {
    it('prices the page in one batched call with account prices, the public price as list price and no identity_optional', function () {
        $prices = fakePrices(['boots-v1' => 16000, 'socks-v1' => 700]);

        $response = pricedPost('catalog/search', ['query' => 'o'], catalogBuyerHeaders())->assertOk();

        expect($prices->calls)->toBe([['boots-v1', 'socks-v1']])
            ->and($prices->buyers)->toBe(['ACME-1'])
            ->and($response->json('products.0.variants.0.price'))->toBe(['amount' => 16000, 'currency' => 'USD'])
            ->and($response->json('products.0.variants.0'))->not->toHaveKey('list_price')
            ->and($response->json('products.1.variants.0.price'))->toBe(['amount' => 700, 'currency' => 'USD'])
            ->and($response->json('products.1.variants.0.list_price'))->toBe(['amount' => 900, 'currency' => 'USD'])
            ->and($response->json('products.1.variants.0.metadata')[PRICING_NS.'.pricing'])->toMatchArray(['basis' => 'account', 'source' => 'price_provider'])
            ->and(messagesWithCode($response, 'identity_optional'))->toBe([]);
    });

    it('maps availability from one call, and stock per location while inventory is on', function () {
        config(['barker.extensions.inventory.enabled' => true]);
        fakePrices(['boots-v1' => 11000, 'socks-v1' => 800]);
        $availability = fakeAvailability([
            'boots-v1' => new ItemAvailability(true, ItemAvailability::IN_STOCK, [new LocationStock('store-1', 4, true, 'Downtown'), new LocationStock('store-2', 0, false)]),
            'socks-v1' => new ItemAvailability(false, ItemAvailability::DISCONTINUED),
        ]);

        $response = pricedPost('catalog/search', ['query' => 'o'], catalogBuyerHeaders())->assertOk();

        expect($availability->calls)->toBe([['boots-v1', 'socks-v1']])
            ->and($response->json('products.0.variants.0.availability'))->toBe(['available' => true, 'status' => 'in_stock'])
            ->and($response->json('products.0.variants.0.metadata')[PRICING_NS.'.inventory'])->toBe(['locations' => [
                ['location_id' => 'store-1', 'name' => 'Downtown', 'quantity' => 4, 'available' => true],
                ['location_id' => 'store-2', 'quantity' => 0, 'available' => false],
            ]])
            ->and($response->json('products.1.variants.0.availability'))->toBe(['available' => false, 'status' => 'discontinued'])
            ->and($response->json('products.1.variants.0.metadata'))->not->toHaveKey(PRICING_NS.'.inventory');
    });

    it('keeps inventory out while the extension is off', function () {
        fakePrices(['boots-v1' => 11000]);
        fakeAvailability(['boots-v1' => new ItemAvailability(true, null, [new LocationStock('store-1', 4)])]);

        expect(pricedPost('catalog/product', ['id' => 'boots'], catalogBuyerHeaders())->json('product.variants.0.metadata'))->not->toHaveKey(PRICING_NS.'.inventory');
    });

    it('sends private, no-store', function () {
        fakePrices(['boots-v1' => 11000]);

        $response = pricedPost('catalog/product', ['id' => 'boots'], catalogBuyerHeaders());

        expect(array_map('trim', explode(',', (string) $response->headers->get('Cache-Control'))))->toEqualCanonicalizing(['private', 'no-store'])
            ->and($response->headers->get('Vary'))->toBe('Authorization, UCP-Agent');
    });
});

describe('fail closed (AC 47)', function () {
    it('answers 503 pricing_unavailable with Retry-After when the provider fails, never public prices', function (Throwable $failure) {
        fakePrices()->failWith($failure);

        $response = pricedPost('catalog/search', ['query' => 'boots'], catalogBuyerHeaders());

        $response->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('messages.0.code', 'pricing_unavailable')
            ->assertJsonMissingPath('products');
        expect((string) $response->getContent())->not->toContain('12000');
    })->with([
        'PricingUnavailableException' => [new PricingUnavailableException('ERP timeout')],
        'any throwable' => [new TypeError('bad')],
    ]);

    it('follows errors.retry_after', function () {
        config(['barker.errors.retry_after' => 90]);
        fakePrices()->failWith(new PricingUnavailableException('down'));

        pricedPost('catalog/lookup', ['ids' => ['boots']], catalogBuyerHeaders())->assertStatus(503)->assertHeader('Retry-After', '90');
    });

    it('answers 503 availability_unavailable when availability fails', function () {
        fakePrices(['boots-v1' => 11000]);
        fakeAvailability()->failWith(new RuntimeException('stock service down'));

        pricedPost('catalog/product', ['id' => 'boots'], catalogBuyerHeaders())
            ->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('messages.0.code', 'availability_unavailable');
    });
});

describe('quantity pricing (AC 48)', function () {
    beforeEach(fn () => config(['barker.extensions.quantity_pricing.enabled' => true]));

    it('prices each requested quantity in one call for a linked buyer', function () {
        $prices = fakePrices(['boots-v1' => 11000, 'socks-v1' => 800])
            ->quantity(10, ['boots-v1' => 10500, 'socks-v1' => null])
            ->failQuantity(50);
        Exceptions::fake();

        $response = pricedPost('catalog/lookup', ['ids' => ['boots', 'socks'], 'context' => [PRICING_NS.'.quantities' => [10, 50]]], catalogBuyerHeaders())->assertOk();

        expect($prices->quantityCalls)->toBe([
            ['quantity' => 10, 'variants' => ['boots-v1', 'socks-v1']],
            ['quantity' => 50, 'variants' => ['boots-v1', 'socks-v1']],
        ]);

        $boots = $response->json('products.0.variants.0.metadata')[PRICING_NS.'.quantity_pricing'];
        $socks = $response->json('products.1.variants.0.metadata')[PRICING_NS.'.quantity_pricing'];

        expect($boots[0])->toMatchArray(['quantity' => 10, 'status' => 'available', 'unit_price' => ['amount' => 10500, 'currency' => 'USD']])
            ->and($boots[1])->toBe(['quantity' => 50, 'status' => 'temporarily_unavailable'])
            ->and($socks[0])->toBe(['quantity' => 10, 'status' => 'price_unavailable']);
    });

    it('skips items that need configuration', function () {
        fakeCatalog()->product('custom', title: 'Custom', price: 5000, requiresConfiguration: true);
        $prices = fakePrices(['custom-v1' => 5000])->quantity(5, ['custom-v1' => 4000]);

        $response = pricedPost('catalog/product', ['id' => 'custom', 'context' => [PRICING_NS.'.quantities' => [5]]], catalogBuyerHeaders());

        expect($prices->quantityCalls)->toBe([])
            ->and($response->json('product.variants.0.metadata'))->not->toHaveKey(PRICING_NS.'.quantity_pricing');
    });

    it('tells an unlinked caller quantity pricing needs an account, without calling the provider', function () {
        $prices = fakePrices();

        $response = pricedPost('catalog/product', ['id' => 'boots', 'context' => [PRICING_NS.'.quantities' => [5]]]);

        expect($prices->quantityCalls)->toBe([])
            ->and(messagesWithCode($response, PRICING_NS.'.quantity_pricing_requires_account'))->toHaveCount(1);
    });

    it('refuses quantities outside the rules with 400', function (mixed $quantities) {
        pricedPost('catalog/product', ['id' => 'boots', 'context' => [PRICING_NS.'.quantities' => $quantities]])
            ->assertStatus(400)
            ->assertJsonPath('messages.0.code', 'invalid_request')
            ->assertJsonPath('messages.0.path', "$.context['".PRICING_NS.".quantities']");
    })->with([
        'empty' => [[]],
        'more than three' => [[1, 2, 3, 4]],
        'duplicates' => [[5, 5]],
        'zero' => [[0]],
        'over 10,000' => [[10_001]],
        'a string' => [['5']],
        'not a list' => [5],
    ]);

    it('ignores quantities while the extension is off', function () {
        config(['barker.extensions.quantity_pricing.enabled' => false]);
        $prices = fakePrices(['boots-v1' => 11000]);

        pricedPost('catalog/product', ['id' => 'boots', 'context' => [PRICING_NS.'.quantities' => [0]]], catalogBuyerHeaders())->assertOk();

        expect($prices->quantityCalls)->toBe([]);
    });
});

describe('configuration (AC 49)', function () {
    beforeEach(function () {
        config(['barker.extensions.configuration.enabled' => true]);
        fakeCatalog()->product('door', title: 'Door kit', price: 40000, requiresConfiguration: true);
    });

    it('adds the questions and a configuration_review message for items that need configuring', function () {
        $options = fakeOptions(['door' => [new ConfigurationQuestion('handing', 'Door handing', 'choice', true, ['LH', 'RH'])]]);

        $response = pricedPost('catalog/search', ['query' => 'o']);

        expect($options->calls)->toBe([['door']])
            ->and($response->json('products.2.metadata')[PRICING_NS.'.configuration'])->toBe([
                'status' => 'required',
                'questions' => [['id' => 'handing', 'label' => 'Door handing', 'type' => 'choice', 'required' => true, 'choices' => ['LH', 'RH']]],
            ])
            ->and(messagesWithCode($response, PRICING_NS.'.configuration_review')[0])->toMatchArray(['type' => 'info', 'path' => '$.products[2]'])
            ->and($response->json('products.0'))->not->toHaveKey('metadata');
    });

    it('marks the configuration unknown when the source knows no questions', function () {
        fakeOptions();

        expect(pricedPost('catalog/product', ['id' => 'door'])->json('product.metadata')[PRICING_NS.'.configuration'])->toBe(['status' => 'unknown', 'questions' => []]);
    });

    it('reports a failing source and marks the configuration unavailable', function () {
        Exceptions::fake();
        fakeOptions()->failWith(new RuntimeException('options down'));

        $response = pricedPost('catalog/product', ['id' => 'door'])->assertOk();

        expect($response->json('product.metadata')[PRICING_NS.'.configuration']['status'])->toBe('unavailable');
        Exceptions::assertReported(RuntimeException::class);
    });
});

describe('product extensions (AC 50)', function () {
    it('lets a tagged extension add namespaced metadata, messages and policies', function () {
        tagProductExtension(new class implements ProductExtension
        {
            public function key(): string
            {
                return 'warranty';
            }

            public function extend(ProductContext $context): ExtensionResult
            {
                return new ExtensionResult(
                    metadata: [$context->key('warranty') => ['years' => 2]],
                    variantMetadata: [$context->variants[0]->id => [$context->key('lead_time') => '3 days']],
                    messages: [Message::info('Two-year warranty.', $context->key('warranty'), $context->path)],
                    policies: [['type' => $context->key('policy.warranty'), 'description' => ['plain' => 'Two years.'], 'applies_to' => [$context->path]]],
                );
            }
        });

        $response = pricedPost('catalog/product', ['id' => 'boots'])->assertOk();

        expect($response->json('product.metadata'))->toBe([PRICING_NS.'.warranty' => ['years' => 2]])
            ->and($response->json('product.variants.0.metadata')[PRICING_NS.'.lead_time'])->toBe('3 days')
            ->and(messagesWithCode($response, PRICING_NS.'.warranty')[0]['path'])->toBe('$.product')
            ->and($response->json('policies.0.type'))->toBe(PRICING_NS.'.policy.warranty');
    });

    it('reports an extension writing outside the namespace and leaves its block out', function () {
        Exceptions::fake();
        tagProductExtension(new class implements ProductExtension
        {
            public function key(): string
            {
                return 'rogue';
            }

            public function extend(ProductContext $context): ExtensionResult
            {
                return new ExtensionResult(metadata: ['com.other.rogue' => true, $context->key('rogue') => true]);
            }
        });

        $response = pricedPost('catalog/product', ['id' => 'boots'])->assertOk();

        expect($response->json('product'))->not->toHaveKey('metadata');
        Exceptions::assertReported(InvalidExtensionException::class);
    });

    it('reports a throwing extension and still answers', function () {
        Exceptions::fake();
        tagProductExtension(new class implements ProductExtension
        {
            public function key(): string
            {
                return 'broken';
            }

            public function extend(ProductContext $context): ExtensionResult
            {
                throw new LogicException('broken extension');
            }
        });

        $response = pricedPost('catalog/search', ['query' => 'boots'])->assertOk();

        expect($response->json('products.0.variants.0.metadata'))->toHaveKey(PRICING_NS.'.pricing');
        Exceptions::assertReported(LogicException::class);
    });
});
