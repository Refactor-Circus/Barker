<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Extensions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;

/**
 * `extensions.quantity_pricing`: a linked buyer's unit price at each
 * quantity requested in `context["{ns}.quantities"]`, for items that need
 * no configuration, as variant `metadata["{ns}.quantity_pricing"]`: a list
 * of `{quantity, status, unit_price?, observed_at?}` where `status` is
 * `available`, `temporarily_unavailable` (the provider call failed) or
 * `price_unavailable`.
 */
final readonly class QuantityPricingExtension implements ProductExtension
{
    public function __construct(private Repository $config) {}

    public function key(): string
    {
        return 'quantity_pricing';
    }

    public function extend(ProductContext $context): ExtensionResult
    {
        if ($context->buyer === null
            || $context->requestedQuantities === []
            || $context->item->requiresConfiguration
            || ! (bool) $this->config->get('barker.extensions.quantity_pricing.enabled', false)
        ) {
            return ExtensionResult::empty();
        }

        $variants = [];

        foreach ($context->variants as $variant) {
            $entries = [];

            foreach ($context->requestedQuantities as $quantity) {
                $price = $context->quantityPrices[$quantity][$variant->id] ?? null;

                $entries[] = match (true) {
                    in_array($quantity, $context->failedQuantities, true) => ['quantity' => $quantity, 'status' => 'temporarily_unavailable'],
                    $price instanceof QuantityPrice && $price->quantity === $quantity => [
                        'quantity' => $quantity,
                        'status' => 'available',
                        'unit_price' => $price->unitPrice->toArray(),
                        'observed_at' => $context->observedAt->toIso8601ZuluString(),
                    ],
                    default => ['quantity' => $quantity, 'status' => 'price_unavailable'],
                };
            }

            $variants[$variant->id] = [$context->key('quantity_pricing') => $entries];
        }

        return new ExtensionResult(variantMetadata: $variants);
    }
}
