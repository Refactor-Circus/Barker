<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * An amount Barker cannot put on the wire: an unknown currency, a negative
 * amount, a result past 2^53 - 1, a quantity under one or a value that is
 * not a decimal number.
 */
final class InvalidMoneyException extends BarkerException
{
    public static function unknownCurrency(string $currency): self
    {
        return new self(sprintf('Currency [%s] is not an ISO 4217 currency.', $currency));
    }

    public static function negative(string $amount): self
    {
        return new self(sprintf('Amount [%s] is negative.', $amount));
    }

    public static function overflow(string $amount): self
    {
        return new self(sprintf('Amount [%s] is larger than 2^53 - 1 minor units.', $amount));
    }

    public static function quantity(int $quantity): self
    {
        return new self(sprintf('Quantity [%d] is under 1.', $quantity));
    }

    public static function notDecimal(string $amount): self
    {
        return new self(sprintf('Amount [%s] is not a decimal number.', $amount));
    }
}
