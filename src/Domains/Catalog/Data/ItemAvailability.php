<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * A variant's availability for a buyer (`availability.json`), with stock
 * per location for the inventory extension.
 *
 * `status` is one of the well-known values: `in_stock`, `backorder`,
 * `preorder`, `out_of_stock`, `discontinued`.
 */
final readonly class ItemAvailability
{
    public const string IN_STOCK = 'in_stock';

    public const string BACKORDER = 'backorder';

    public const string PREORDER = 'preorder';

    public const string OUT_OF_STOCK = 'out_of_stock';

    public const string DISCONTINUED = 'discontinued';

    /**
     * @param  list<LocationStock>  $locations
     */
    public function __construct(
        public ?bool $available = null,
        public ?string $status = null,
        public array $locations = [],
    ) {}

    /**
     * The variant `availability` member; empty when nothing is known.
     *
     * @return array{available?: bool, status?: string}
     */
    public function toArray(): array
    {
        $availability = [];

        if ($this->available !== null) {
            $availability['available'] = $this->available;
        }

        if ($this->status !== null) {
            $availability['status'] = $this->status;
        }

        return $availability;
    }
}
