<?php

declare(strict_types=1);

use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Exceptions\InvalidMoneyException;

it('converts decimals to minor units with the currency exponent', function (string|int $amount, string $currency, int $quantity, int $minor) {
    $money = Money::fromDecimal($amount, $currency, $quantity);

    expect($money->amount)->toBe($minor)
        ->and($money->currency)->toBe($currency);
})->with([
    'two decimals' => ['19.99', 'USD', 1, 1999],
    'integer' => [20, 'USD', 1, 2000],
    'zero exponent' => ['1500', 'JPY', 1, 1500],
    'three decimals' => ['1.234', 'KWD', 1, 1234],
    'rounds half up' => ['0.005', 'USD', 1, 1],
    'rounds down below half' => ['0.0049', 'USD', 1, 0],
    'rounds once after the quantity' => ['19.995', 'USD', 3, 5999],
    'quantity' => ['2.50', 'EUR', 4, 1000],
    'zero' => ['0', 'USD', 1, 0],
]);

it('keeps minor amounts as given', function () {
    expect(Money::fromMinor(1999, 'USD')->toArray())->toBe(['amount' => 1999, 'currency' => 'USD'])
        ->and(Money::fromMinor(0, 'USD')->isZero())->toBeTrue()
        ->and(Money::fromMinor(Money::MAX_AMOUNT, 'USD')->amount)->toBe(9007199254740991);
});

it('rejects amounts it cannot put on the wire', function (Closure $make) {
    expect($make)->toThrow(InvalidMoneyException::class);
})->with([
    'unknown currency' => [fn () => Money::fromDecimal('1.00', 'XYZ')],
    'lowercase currency' => [fn () => Money::fromMinor(100, 'usd')],
    'negative decimal' => [fn () => Money::fromDecimal('-0.01', 'USD')],
    'negative minor' => [fn () => Money::fromMinor(-1, 'USD')],
    'past 2^53 - 1' => [fn () => Money::fromDecimal('90071992547409.92', 'USD')],
    'minor past 2^53 - 1' => [fn () => Money::fromMinor(Money::MAX_AMOUNT + 1, 'USD')],
    'overflow through quantity' => [fn () => Money::fromDecimal('90071992547409.91', 'USD', 2)],
    'quantity under one' => [fn () => Money::fromDecimal('1.00', 'USD', 0)],
    'not a number' => [fn () => Money::fromDecimal('ten', 'USD')],
]);

it('rejects floats', function () {
    expect(fn () => Money::fromDecimal(19.99, 'USD'))->toThrow(TypeError::class);
});
