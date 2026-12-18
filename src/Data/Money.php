<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Data;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use RefactorCircus\Barker\Exceptions\InvalidMoneyException;
use RefactorCircus\Barker\Support\IsoCurrencies;

/**
 * An amount in integer minor units of an ISO 4217 currency, as UCP puts
 * prices on the wire (`{amount, currency}`): never a float, never negative,
 * never past 2^53 - 1 so every JSON client reads it exactly.
 */
final readonly class Money
{
    /**
     * The largest integer a JSON number carries exactly (2^53 - 1).
     */
    public const int MAX_AMOUNT = 9007199254740991;

    private function __construct(
        public int $amount,
        public string $currency,
    ) {}

    /**
     * An amount already in minor units: `fromMinor(1999, 'USD')` is $19.99.
     */
    public static function fromMinor(int $amount, string $currency): self
    {
        self::assertCurrency($currency);

        if ($amount < 0) {
            throw InvalidMoneyException::negative((string) $amount);
        }

        if ($amount > self::MAX_AMOUNT) {
            throw InvalidMoneyException::overflow((string) $amount);
        }

        return new self($amount, $currency);
    }

    /**
     * A decimal amount in major units, times a quantity, rounded HALF_UP
     * once to the currency's minor unit: `fromDecimal('19.995', 'USD', 3)`
     * is 5999. A decimal string or an integer only, so no float precision
     * is ever lost on the way.
     */
    public static function fromDecimal(string|int $amount, string $currency, int $quantity = 1): self
    {
        $exponent = self::assertCurrency($currency);

        if ($quantity < 1) {
            throw InvalidMoneyException::quantity($quantity);
        }

        try {
            $decimal = BigDecimal::of($amount);
        } catch (MathException) {
            throw InvalidMoneyException::notDecimal((string) $amount);
        }

        if ($decimal->isNegative()) {
            throw InvalidMoneyException::negative((string) $amount);
        }

        $minor = $decimal->multipliedBy($quantity)->withPointMovedRight($exponent)->toScale(0, RoundingMode::HalfUp);

        if ($minor->isGreaterThan(self::MAX_AMOUNT)) {
            throw InvalidMoneyException::overflow((string) $minor);
        }

        return new self($minor->toInt(), $currency);
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    /**
     * The UCP `price` shape.
     *
     * @return array{amount: int, currency: string}
     */
    public function toArray(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    private static function assertCurrency(string $currency): int
    {
        return IsoCurrencies::exponent($currency) ?? throw InvalidMoneyException::unknownCurrency($currency);
    }
}
