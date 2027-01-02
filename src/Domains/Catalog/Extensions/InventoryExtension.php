<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Extensions;

use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\LocationStock;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Keystone\Packages\PackageRegistry;

/**
 * `extensions.inventory`: a linked buyer's stock per location, as variant
 * `metadata["{ns}.inventory"] = {locations: [{location_id, name?,
 * quantity?, available?}]}`, from the `AvailabilityProvider`.
 */
final readonly class InventoryExtension implements ProductExtension
{
    public function __construct(private PackageRegistry $packages) {}

    public function key(): string
    {
        return 'inventory';
    }

    public function extend(ProductContext $context): ExtensionResult
    {
        if ($context->buyer === null || ! $this->packages->get('barker')->active('inventory')) {
            return ExtensionResult::empty();
        }

        $variants = [];

        foreach ($context->variants as $variant) {
            $locations = ($context->availability[$variant->id] ?? null)->locations ?? [];

            if ($locations !== []) {
                $variants[$variant->id] = [$context->key('inventory') => [
                    'locations' => array_map(fn (LocationStock $stock): array => $stock->toArray(), $locations),
                ]];
            }
        }

        return new ExtensionResult(variantMetadata: $variants);
    }
}
