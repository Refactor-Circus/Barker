<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Illuminate\Contracts\Container\Container;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Barker\Exceptions\InvalidExtensionException;
use Throwable;

/**
 * Runs every service tagged `barker.product_extension` for one product
 * and merges what they add. A metadata key outside the extension
 * namespace throws `InvalidExtensionException`; that and any other
 * throwable is reported, and the extension's block is left out.
 */
final readonly class CatalogExtensions
{
    public function __construct(private Container $container) {}

    public function run(ProductContext $context): ExtensionResult
    {
        $metadata = [];
        $variantMetadata = [];
        $messages = [];
        $policies = [];

        foreach ($this->container->tagged(ProductExtension::TAG) as $extension) {
            if (! $extension instanceof ProductExtension) {
                continue;
            }

            try {
                $result = $extension->extend($context);
                self::assertNamespaced($extension, $result, $context->namespace);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            $metadata = [...$metadata, ...$result->metadata];

            foreach ($result->variantMetadata as $variantId => $keys) {
                $variantMetadata[$variantId] = [...($variantMetadata[$variantId] ?? []), ...$keys];
            }

            $messages = [...$messages, ...$result->messages];
            $policies = [...$policies, ...$result->policies];
        }

        return new ExtensionResult($metadata, $variantMetadata, $messages, $policies);
    }

    /**
     * @throws InvalidExtensionException
     */
    private static function assertNamespaced(ProductExtension $extension, ExtensionResult $result, string $namespace): void
    {
        foreach ($result->keys() as $key) {
            if ($namespace === '' || ($key !== $namespace && ! str_starts_with($key, $namespace.'.'))) {
                throw new InvalidExtensionException(sprintf(
                    'Product extension [%s] wrote metadata key [%s] outside the extension namespace [%s].',
                    $extension->key(),
                    $key,
                    $namespace,
                ));
            }
        }
    }
}
