<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Exceptions\InvalidMoneyException;

/**
 * A buyer's unit price at a quantity.
 */
final readonly class QuantityPrice
{
    public function __construct(
        public int $quantity,
        public Money $unitPrice,
    ) {}

    /**
     * The unit price of a line total, rounded HALF_UP once to the minor
     * unit: a total of 1000 for 3 is a unit price of 333.
     *
     * @throws InvalidMoneyException when the quantity is under 1
     */
    public static function fromTotal(Money $total, int $quantity): self
    {
        if ($quantity < 1) {
            throw InvalidMoneyException::quantity($quantity);
        }

        $unit = BigInteger::of($total->amount)->dividedBy($quantity, RoundingMode::HalfUp);

        return new self($quantity, Money::fromMinor($unit->toInt(), $total->currency));
    }
}
