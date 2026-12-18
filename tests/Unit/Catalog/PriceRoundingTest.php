<?php

declare(strict_types=1);

use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Catalog\Support\ProductPresenter;
use RefactorCircus\Barker\Exceptions\InvalidMoneyException;

it('rounds a line total to a unit price HALF_UP once', function (int $total, int $quantity, int $unit) {
    expect(QuantityPrice::fromTotal(Money::fromMinor($total, 'USD'), $quantity)->unitPrice->amount)->toBe($unit);
})->with([
    'down' => [1000, 3, 333],
    'half rounds up' => [1001, 2, 501],
    'up' => [2000, 3, 667],
    'exact' => [1200, 4, 300],
    'one' => [999, 1, 999],
]);

it('refuses a quantity under one', function () {
    expect(fn () => QuantityPrice::fromTotal(Money::fromMinor(100, 'USD'), 0))->toThrow(InvalidMoneyException::class);
});

it('ranges prices in minor units without float drift', function () {
    expect(ProductPresenter::range([Money::fromMinor(1999, 'USD'), Money::fromMinor(10, 'USD'), Money::fromMinor(9_007_199_254_740_991, 'USD')]))->toBe([
        'min' => ['amount' => 10, 'currency' => 'USD'],
        'max' => ['amount' => 9_007_199_254_740_991, 'currency' => 'USD'],
    ]);
});

it('ranges only the first price\'s currency and nothing for no prices', function () {
    expect(ProductPresenter::range([Money::fromMinor(500, 'USD'), Money::fromMinor(100, 'EUR')]))->toBe([
        'min' => ['amount' => 500, 'currency' => 'USD'],
        'max' => ['amount' => 500, 'currency' => 'USD'],
    ])->and(ProductPresenter::range([]))->toBeNull();
});
