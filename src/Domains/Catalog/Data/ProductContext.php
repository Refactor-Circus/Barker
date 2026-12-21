<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use Carbon\CarbonImmutable;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

/**
 * Everything a product extension may read about one presented product:
 * the item, the variants presented (in order), where the product sits in
 * the response, the caller, and what pricing found.
 *
 * - `prices` / `listPrices`: the presented price and list price per
 *   variant id;
 * - `basis`: `account` for a linked buyer's prices, else `public`;
 * - `availability`: per variant id, for a linked buyer only;
 * - `quantityPrices`: quantity => variant id => unit price (null: no
 *   price), for each requested quantity that was priced;
 *   `failedQuantities` lists those whose call failed;
 * - `questions`: the item's configuration questions, null when none were
 *   asked; `configurationFailed` when the option source failed.
 */
final readonly class ProductContext
{
    public const string BASIS_PUBLIC = 'public';

    public const string BASIS_ACCOUNT = 'account';

    /**
     * @param  list<CatalogVariant>  $variants
     * @param  array<string, Money>  $prices
     * @param  array<string, Money>  $listPrices
     * @param  array<string, ItemAvailability>  $availability
     * @param  array<int, array<string, QuantityPrice|null>>  $quantityPrices
     * @param  list<int>  $failedQuantities
     * @param  list<int>  $requestedQuantities
     * @param  list<ConfigurationQuestion>|null  $questions
     * @param  array<string, mixed>  $context  the request's `context`
     */
    public function __construct(
        public CatalogItem $item,
        public array $variants,
        public string $path,
        public string $namespace,
        public Operation $operation,
        public ?Buyer $buyer,
        public string $basis,
        public CarbonImmutable $observedAt,
        public array $prices = [],
        public array $listPrices = [],
        public array $availability = [],
        public array $quantityPrices = [],
        public array $failedQuantities = [],
        public array $requestedQuantities = [],
        public ?array $questions = null,
        public bool $configurationFailed = false,
        public array $context = [],
    ) {}

    /**
     * The RFC 9535 path of the variant at the index, e.g.
     * `$.products[2].variants[0]`.
     */
    public function variantPath(int $index): string
    {
        return $this->path.'.variants['.$index.']';
    }

    /**
     * A metadata key under the extension namespace: `key('pricing')` is
     * `{ns}.pricing`.
     */
    public function key(string $name): string
    {
        return $this->namespace.'.'.$name;
    }
}
