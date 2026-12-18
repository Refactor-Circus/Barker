<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * What screening made of one item: kept (with the variants that are priced
 * and pass the filters), unpriced, filtered out, or hidden from the caller.
 */
final readonly class ScreenedItem
{
    public const string KEPT = 'kept';

    public const string UNPRICED = 'unpriced';

    public const string FILTERED = 'filtered';

    public const string HIDDEN = 'hidden';

    /**
     * @param  list<CatalogVariant>  $variants
     */
    public function __construct(
        public CatalogItem $item,
        public string $status,
        public array $variants = [],
    ) {}

    public function kept(): bool
    {
        return $this->status === self::KEPT;
    }
}
