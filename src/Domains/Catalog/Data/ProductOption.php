<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * An option axis of a product (`Size`) and its value labels, in display
 * order.
 */
final readonly class ProductOption
{
    /**
     * @param  list<string>  $values
     */
    public function __construct(
        public string $name,
        public array $values,
    ) {}
}
