<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Contracts\AvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogVisibility;
use RefactorCircus\Barker\Domains\Catalog\Contracts\OptionSource;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ConfigurationQuestion;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Domains\Catalog\Data\Media;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductOption;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Domains\Catalog\Data\SelectedOption;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;

/*
|--------------------------------------------------------------------------
| Catalog helpers
|--------------------------------------------------------------------------
|
| An in-memory catalog and fake price, availability, option, visibility
| and buyer seams, each bound into the container and recording its calls,
| plus a negotiated REST call to a catalog operation.
|
|     fakeCatalog()->product('p1', title: 'Boots', price: 1999)
|         ->product('p2', variants: [
|             ['id' => 'p2-blue', 'price' => 2500, 'options' => ['Color' => 'Blue']],
|             ['id' => 'p2-red', 'price' => null, 'options' => ['Color' => 'Red']],
|         ]);
|     fakePrices(['p1-v1' => 1500]);
|     $response = catalogPost('catalog/search', ['query' => 'boots'], catalogBuyerHeaders());
|     expectCatalogSchema($response, 'catalog/search');
|
| A product without `variants` gets one variant, `{id}-v1`, carrying the
| product's `price` (minor units; null for none) and `sku`.
|
*/

const CATALOG_TEST_ENDPOINT = 'https://shop.test/ucp/';

/**
 * The bound in-memory catalog, bound on first use.
 */
function fakeCatalog(): FakeCatalog
{
    $current = app()->bound(CatalogSource::class) ? app(CatalogSource::class) : null;

    if ($current instanceof FakeCatalog) {
        return $current;
    }

    $catalog = new FakeCatalog;
    app()->instance(CatalogSource::class, $catalog);

    return $catalog;
}

/**
 * Bind a price provider answering from the map (variant id => minor
 * units, or null for no price); unmapped variants get no price.
 *
 * @param  array<string, int|null>  $prices
 */
function fakePrices(array $prices = [], string $currency = 'USD'): FakePriceProvider
{
    $provider = new FakePriceProvider($prices, $currency);
    app()->instance(PriceProvider::class, $provider);

    return $provider;
}

/**
 * Bind an availability provider answering from the map (variant id =>
 * availability, or a bool for `{available}` alone).
 *
 * @param  array<string, ItemAvailability|bool>  $availability
 */
function fakeAvailability(array $availability = []): FakeAvailabilityProvider
{
    $provider = new FakeAvailabilityProvider(array_map(
        fn (ItemAvailability|bool $known): ItemAvailability => is_bool($known) ? new ItemAvailability($known, $known ? ItemAvailability::IN_STOCK : ItemAvailability::OUT_OF_STOCK) : $known,
        $availability,
    ));
    app()->instance(AvailabilityProvider::class, $provider);

    return $provider;
}

/**
 * Bind an option source answering from the map (item id => questions).
 *
 * @param  array<string, list<ConfigurationQuestion>>  $questions
 */
function fakeOptions(array $questions = []): FakeOptionSource
{
    $source = new FakeOptionSource($questions);
    app()->instance(OptionSource::class, $source);

    return $source;
}

/**
 * Bind a visibility that hides the given product ids from everyone.
 *
 * @param  list<string>  $ids
 */
function hideProducts(array $ids): FakeVisibility
{
    $visibility = new FakeVisibility($ids);
    app()->instance(CatalogVisibility::class, $visibility);

    return $visibility;
}

/**
 * Bind a buyer resolver mapping every user to the account (null: no
 * account, so the caller stays public).
 */
function fakeBuyer(?string $accountId = 'ACME-1'): FakeBuyerResolver
{
    $resolver = new FakeBuyerResolver($accountId);
    app()->instance(BuyerResolver::class, $resolver);

    return $resolver;
}

/**
 * The `Authorization` header of a linked buyer: a saved user, a token
 * from the test issuer with the scopes (both catalog scopes by default),
 * and a buyer resolver giving that user the account.
 *
 * @param  list<string>|null  $scopes
 * @return array{Authorization: string}
 */
function catalogBuyerHeaders(?array $scopes = null, ?string $accountId = 'ACME-1', ?string $audience = null): array
{
    fakeBuyer($accountId);

    return ['Authorization' => 'Bearer '.issueTestToken($scopes ?? UcpScope::values(), testUser(), $audience)];
}

/**
 * POST a catalog operation (`catalog/search`, `catalog/lookup`,
 * `catalog/product`) as a negotiated platform: the platform profile is
 * faked and `UCP-Agent` and `Request-Id` are sent; headers given win.
 *
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function catalogPost(string $operationPath, array $body, array $headers = []): TestResponse
{
    fakePlatform();

    return test()->postJson(CATALOG_TEST_ENDPOINT.ltrim($operationPath, '/'), $body, ucpHeaders($headers));
}

/**
 * Assert the response matches its UCP schema: the operation's response,
 * or the error envelope for a non-200 or `ucp.status: "error"` body.
 */
function expectCatalogSchema(TestResponse $response, string $operationPath): void
{
    $error = $response->getStatusCode() !== 200 || $response->json('ucp.status') === 'error';

    expect($response)->toMatchUcpSchema($error ? 'common/types/error_response.json' : match (ltrim($operationPath, '/')) {
        'catalog/search' => 'shopping/catalog_search.json#/$defs/search_response',
        'catalog/lookup' => 'shopping/catalog_lookup.json#/$defs/lookup_response',
        'catalog/product' => 'shopping/catalog_lookup.json#/$defs/get_product_response',
        default => throw new RuntimeException("No catalog operation at [{$operationPath}]."),
    });
}

/**
 * Build a test variant.
 *
 * @param  array<string, string>  $options  name => label
 */
function catalogVariant(string $id, ?int $price = 1999, array $options = [], ?string $sku = null, ?int $compareAt = null, bool $free = false, string $currency = 'USD', ?string $title = null): CatalogVariant
{
    return new CatalogVariant(
        id: $id,
        title: $title ?? ($options === [] ? $id : implode(' / ', $options)),
        price: $price === null ? null : Money::fromMinor($price, $currency),
        compareAtPrice: $compareAt === null ? null : Money::fromMinor($compareAt, $currency),
        isFree: $free,
        options: array_map(fn (string $name, string $label): SelectedOption => new SelectedOption($name, $label), array_keys($options), array_values($options)),
        sku: $sku,
    );
}

final class FakeCatalog implements CatalogSource
{
    /**
     * @var array<string, CatalogItem>
     */
    public array $items = [];

    /**
     * @var array<string, array{product: string, variant: string|null}>
     */
    public array $aliases = [];

    /**
     * @var list<array{query: string|null, page: int, per_page: int}>
     */
    public array $searches = [];

    /**
     * @var list<list<string>>
     */
    public array $resolves = [];

    public ?Throwable $failure = null;

    /**
     * Add a product. `variants` entries are `CatalogVariant`s or arrays of
     * `{id, price?, options?: name => label, sku?, compare_at?, free?,
     * currency?, title?}`; none gives one variant `{id}-v1` at `price`.
     * `options` lists the axes, name => labels.
     *
     * @param  list<CatalogVariant|array<string, mixed>>  $variants
     * @param  array<string, list<string>>  $options
     * @param  list<string>  $categories
     * @param  list<string>  $tags
     */
    public function product(
        string $id,
        ?string $title = null,
        ?int $price = 1999,
        array $variants = [],
        array $options = [],
        array $categories = [],
        ?int $compareAt = null,
        bool $free = false,
        bool $requiresConfiguration = false,
        ?string $description = null,
        ?string $url = null,
        ?string $sku = null,
        array $tags = [],
        ?string $handle = null,
        ?string $image = null,
        ?CarbonImmutable $updatedAt = null,
        string $currency = 'USD',
    ): self {
        $built = [];

        foreach ($variants === [] ? [['id' => $id.'-v1', 'price' => $price, 'sku' => $sku, 'compare_at' => $compareAt, 'free' => $free, 'title' => $title ?? ucfirst($id)]] : $variants as $variant) {
            $built[] = $variant instanceof CatalogVariant ? $variant : catalogVariant(
                id: (string) $variant['id'],
                price: array_key_exists('price', $variant) ? $variant['price'] : $price,
                options: $variant['options'] ?? [],
                sku: $variant['sku'] ?? null,
                compareAt: $variant['compare_at'] ?? null,
                free: (bool) ($variant['free'] ?? false),
                currency: $variant['currency'] ?? $currency,
                title: $variant['title'] ?? null,
            );
        }

        return $this->add(new CatalogItem(
            id: $id,
            title: $title ?? ucfirst($id),
            variants: $built,
            description: $description,
            options: array_map(fn (string $name, array $values): ProductOption => new ProductOption($name, $values), array_keys($options), array_values($options)),
            categories: $categories,
            url: $url,
            handle: $handle,
            media: $image === null ? [] : [new Media($image, altText: $title)],
            tags: $tags,
            requiresConfiguration: $requiresConfiguration,
            sourceUpdatedAt: $updatedAt,
        ));
    }

    public function add(CatalogItem $item): self
    {
        $this->items[$item->id] = $item;

        return $this;
    }

    /**
     * Add `count` simple products `{prefix}1`.. at the price.
     */
    public function many(int $count, string $prefix = 'p', ?int $price = 1000): self
    {
        for ($index = 1; $index <= $count; $index++) {
            $this->product($prefix.$index, title: 'Item '.$prefix.$index, price: $price);
        }

        return $this;
    }

    public function alias(string $alias, string $product, ?string $variant = null): self
    {
        $this->aliases[$alias] = ['product' => $product, 'variant' => $variant];

        return $this;
    }

    public function failWith(Throwable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    public function search(SearchCatalogData $query, int $page, int $perPage): CatalogPage
    {
        $this->searches[] = ['query' => $query->query, 'page' => $page, 'per_page' => $perPage];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $needle = strtolower(trim((string) $query->query));
        $matches = array_values(array_filter(
            $this->items,
            fn (CatalogItem $item): bool => $needle === '' || str_contains(strtolower($item->title), $needle),
        ));

        return new CatalogPage(
            array_slice($matches, ($page - 1) * $perPage, $perPage),
            count($matches) > $page * $perPage,
        );
    }

    public function resolve(array $ids): array
    {
        $this->resolves[] = $ids;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $resolved = [];

        foreach ($ids as $id) {
            $resolved[$id] = $this->resolveOne($id);
        }

        return $resolved;
    }

    private function resolveOne(string $id): ?ResolvedInput
    {
        if (isset($this->items[$id])) {
            return new ResolvedInput($this->items[$id], null, ResolvedInput::FEATURED);
        }

        if (isset($this->aliases[$id])) {
            $alias = $this->aliases[$id];

            return isset($this->items[$alias['product']]) ? new ResolvedInput($this->items[$alias['product']], $alias['variant'], ResolvedInput::ALIAS) : null;
        }

        foreach ($this->items as $item) {
            foreach ($item->variants as $variant) {
                if ($variant->id === $id || ($variant->sku !== null && strcasecmp($variant->sku, $id) === 0)) {
                    return new ResolvedInput($item, $variant->id, ResolvedInput::EXACT);
                }
            }
        }

        return null;
    }
}

final class FakePriceProvider implements PriceProvider
{
    /**
     * The variant ids of each `prices()` call.
     *
     * @var list<list<string>>
     */
    public array $calls = [];

    /**
     * The quantity and variant ids of each `quantityPrices()` call.
     *
     * @var list<array{quantity: int, variants: list<string>}>
     */
    public array $quantityCalls = [];

    /**
     * The account ids priced for.
     *
     * @var list<string>
     */
    public array $buyers = [];

    public ?Throwable $failure = null;

    /**
     * quantity => variant id => unit price in minor units (null: none).
     *
     * @var array<int, array<string, int|null>>
     */
    public array $quantities = [];

    /**
     * @var list<int>
     */
    public array $failingQuantities = [];

    /**
     * @param  array<string, int|null>  $prices
     */
    public function __construct(public array $prices = [], public string $currency = 'USD') {}

    public function failWith(Throwable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    /**
     * @param  array<string, int|null>  $unitPrices
     */
    public function quantity(int $quantity, array $unitPrices): self
    {
        $this->quantities[$quantity] = $unitPrices;

        return $this;
    }

    public function failQuantity(int $quantity): self
    {
        $this->failingQuantities[] = $quantity;

        return $this;
    }

    public function prices(Buyer $buyer, array $variants): array
    {
        $this->calls[] = array_map(fn (CatalogVariant $variant): string => $variant->id, $variants);
        $this->buyers[] = $buyer->accountId;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $prices = [];

        foreach ($variants as $variant) {
            $amount = $this->prices[$variant->id] ?? null;
            $prices[$variant->id] = $amount === null ? null : Money::fromMinor($amount, $this->currency);
        }

        return $prices;
    }

    public function quantityPrices(Buyer $buyer, array $variants, int $quantity): array
    {
        $this->quantityCalls[] = ['quantity' => $quantity, 'variants' => array_map(fn (CatalogVariant $variant): string => $variant->id, $variants)];

        if (in_array($quantity, $this->failingQuantities, true)) {
            throw new RuntimeException('Quantity pricing is down.');
        }

        $prices = [];

        foreach ($variants as $variant) {
            $amount = $this->quantities[$quantity][$variant->id] ?? null;
            $prices[$variant->id] = $amount === null ? null : new QuantityPrice($quantity, Money::fromMinor($amount, $this->currency));
        }

        return $prices;
    }
}

final class FakeAvailabilityProvider implements AvailabilityProvider
{
    /**
     * @var list<list<string>>
     */
    public array $calls = [];

    public ?Throwable $failure = null;

    /**
     * @param  array<string, ItemAvailability>  $availability
     */
    public function __construct(public array $availability = []) {}

    public function failWith(Throwable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    public function availability(Buyer $buyer, array $variants): array
    {
        $this->calls[] = array_map(fn (CatalogVariant $variant): string => $variant->id, $variants);

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return array_intersect_key($this->availability, array_flip(end($this->calls)));
    }
}

final class FakeOptionSource implements OptionSource
{
    /**
     * @var list<list<string>>
     */
    public array $calls = [];

    public ?Throwable $failure = null;

    /**
     * @param  array<string, list<ConfigurationQuestion>>  $questions
     */
    public function __construct(public array $questions = []) {}

    public function failWith(Throwable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    public function questionsFor(array $items): array
    {
        $this->calls[] = array_map(fn (CatalogItem $item): string => $item->id, $items);

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return array_intersect_key($this->questions, array_flip(end($this->calls)));
    }
}

final class FakeVisibility implements CatalogVisibility
{
    /**
     * The user of each call (null for a public caller).
     *
     * @var list<Authenticatable|null>
     */
    public array $users = [];

    /**
     * @param  list<string>  $hidden
     */
    public function __construct(public array $hidden = []) {}

    public function visible(array $items, ?Authenticatable $user): array
    {
        $this->users[] = $user;

        return array_values(array_filter($items, fn (CatalogItem $item): bool => ! in_array($item->id, $this->hidden, true)));
    }
}

final class FakeBuyerResolver implements BuyerResolver
{
    public int $calls = 0;

    public function __construct(public ?string $accountId = 'ACME-1') {}

    public function resolve(Authenticatable $user): ?Buyer
    {
        $this->calls++;

        return $this->accountId === null ? null : new Buyer($this->accountId, $user);
    }
}
