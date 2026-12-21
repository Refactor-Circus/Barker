<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * Stock of one variant at one location.
 */
final readonly class LocationStock
{
    public function __construct(
        public string $locationId,
        public ?int $quantity = null,
        public ?bool $available = null,
        public ?string $name = null,
    ) {}

    /**
     * @return array{location_id: string, name?: string, quantity?: int, available?: bool}
     */
    public function toArray(): array
    {
        $stock = ['location_id' => $this->locationId];

        if ($this->name !== null) {
            $stock['name'] = $this->name;
        }

        if ($this->quantity !== null) {
            $stock['quantity'] = $this->quantity;
        }

        if ($this->available !== null) {
            $stock['available'] = $this->available;
        }

        return $stock;
    }
}
