<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * What one lookup identifier resolved to: the item, the variant when the
 * identifier named one, and how it matched.
 *
 * - `exact`: a variant id or SKU;
 * - `featured`: a product id (the featured variant stands for it);
 * - `alias`: a superseded identifier that now names this item or variant.
 */
final readonly class ResolvedInput
{
    public const string EXACT = 'exact';

    public const string FEATURED = 'featured';

    public const string ALIAS = 'alias';

    public function __construct(
        public CatalogItem $item,
        public ?string $variantId = null,
        public string $match = self::FEATURED,
    ) {}
}
