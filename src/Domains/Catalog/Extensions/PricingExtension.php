<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Extensions;

use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Keystone\Packages\PackageRegistry;

/**
 * `extensions.pricing`: says where each variant's price came from, as
 * variant `metadata["{ns}.pricing"]`:
 * `{basis: public|account, source, observed_at, source_updated_at?,
 * requires_revalidation: true}`. Public prices come from the `catalog`,
 * account prices from the `price_provider`.
 */
final readonly class PricingExtension implements ProductExtension
{
    public function __construct(private PackageRegistry $packages) {}

    public function key(): string
    {
        return 'pricing';
    }

    public function extend(ProductContext $context): ExtensionResult
    {
        if (! $this->packages->get('barker')->active('pricing')) {
            return ExtensionResult::empty();
        }

        $pricing = [
            'basis' => $context->basis,
            'source' => $context->basis === ProductContext::BASIS_ACCOUNT ? 'price_provider' : 'catalog',
            'observed_at' => $context->observedAt->toIso8601ZuluString(),
            ...($context->item->sourceUpdatedAt === null ? [] : ['source_updated_at' => $context->item->sourceUpdatedAt->utc()->toIso8601ZuluString()]),
            'requires_revalidation' => true,
        ];

        $variants = [];

        foreach ($context->variants as $variant) {
            $variants[$variant->id] = [$context->key('pricing') => $pricing];
        }

        return new ExtensionResult(variantMetadata: $variants);
    }
}
