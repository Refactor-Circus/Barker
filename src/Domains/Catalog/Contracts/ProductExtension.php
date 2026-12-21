<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Contracts;

use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;

/**
 * Adds vendor data to every presented product. Tag the service
 * `barker.product_extension` (`ProductExtension::TAG`).
 *
 * An extension writes only `metadata` keys under the extension namespace
 * (`{ns}` or `{ns}.*`, on the product or a variant), messages and
 * policies; the standard fields are the presenter's. A key outside the
 * namespace throws `InvalidExtensionException`; any throwable is reported
 * and the extension's block is left out, without failing the request.
 */
interface ProductExtension
{
    public const string TAG = 'barker.product_extension';

    /**
     * A short name for the extension, e.g. `pricing`.
     */
    public function key(): string;

    public function extend(ProductContext $context): ExtensionResult;
}
