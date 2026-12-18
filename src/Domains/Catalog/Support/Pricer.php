<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Contracts\AvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Throwable;

/**
 * Prices a batch of items for the caller, failing closed.
 *
 * - A public caller gets each variant's public `price`, with its
 *   compare-at price as `list_price`.
 * - A linked buyer gets one `PriceProvider::prices()` call and one
 *   `AvailabilityProvider::availability()` call per batch; `list_price`
 *   is the public (or compare-at) price when that is higher. Any
 *   throwable answers 503 `pricing_unavailable` or
 *   `availability_unavailable`, never public prices.
 *
 * A variant without a price, or with a price of 0 it is not marked free
 * for, stays unpriced.
 */
final readonly class Pricer
{
    public function __construct(
        private PriceProvider $prices,
        private AvailabilityProvider $availability,
        private Repository $config,
    ) {}

    /**
     * @param  list<CatalogItem>  $items
     *
     * @throws ProtocolErrorException `pricing_unavailable` or `availability_unavailable`
     */
    public function price(array $items, PriceSheet $sheet): void
    {
        $variants = self::variants($items);

        if ($variants === []) {
            return;
        }

        if ($sheet->buyer === null) {
            foreach ($variants as $variant) {
                if ($variant->price !== null && self::presentable($variant->price, $variant)) {
                    $sheet->price($variant->id, $variant->price, self::higher($variant->price, [$variant->compareAtPrice]));
                }
            }

            return;
        }

        try {
            $prices = $this->prices->prices($sheet->buyer, $variants);
        } catch (Throwable $exception) {
            throw $this->unavailable('pricing_unavailable', 'pricing_unavailable_error', $exception);
        }

        foreach ($variants as $variant) {
            $price = $prices[$variant->id] ?? null;

            if ($price instanceof Money && self::presentable($price, $variant)) {
                $sheet->price($variant->id, $price, self::higher($price, [$variant->price, $variant->compareAtPrice]));
            }
        }

        try {
            $availability = $this->availability->availability($sheet->buyer, $variants);
        } catch (Throwable $exception) {
            throw $this->unavailable('availability_unavailable', 'availability_unavailable', $exception);
        }

        foreach ($variants as $variant) {
            $known = $availability[$variant->id] ?? null;

            if ($known instanceof ItemAvailability) {
                $sheet->available($variant->id, $known);
            }
        }
    }

    /**
     * One `quantityPrices()` call per quantity for a linked buyer. A call
     * that throws marks its quantity failed instead of failing the request.
     *
     * @param  list<CatalogVariant>  $variants
     * @param  list<int>  $quantities
     */
    public function quantities(array $variants, array $quantities, PriceSheet $sheet): void
    {
        if ($sheet->buyer === null || $variants === []) {
            return;
        }

        foreach ($quantities as $quantity) {
            try {
                $prices = $this->prices->quantityPrices($sheet->buyer, $variants, $quantity);
            } catch (Throwable $exception) {
                report($exception);
                $sheet->quantityFailed($quantity);

                continue;
            }

            $sheet->quantity($quantity, $prices);
        }
    }

    /**
     * @param  list<CatalogItem>  $items
     * @return list<CatalogVariant>
     */
    private static function variants(array $items): array
    {
        $variants = [];

        foreach ($items as $item) {
            foreach ($item->variants as $variant) {
                $variants[$variant->id] ??= $variant;
            }
        }

        return array_values($variants);
    }

    private static function presentable(Money $price, CatalogVariant $variant): bool
    {
        return $price->amount > 0 || $variant->isFree;
    }

    /**
     * The highest candidate in the price's currency that is above it.
     *
     * @param  list<Money|null>  $candidates
     */
    private static function higher(Money $price, array $candidates): ?Money
    {
        $highest = null;

        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate->currency === $price->currency && $candidate->amount > $price->amount
                && ($highest === null || $candidate->amount > $highest->amount)) {
                $highest = $candidate;
            }
        }

        return $highest;
    }

    private function unavailable(string $code, string $text, Throwable $previous): ProtocolErrorException
    {
        $content = __('barker::catalog.'.$text);

        return ProtocolErrorException::unavailable(
            $code,
            max(1, (int) $this->config->get('barker.errors.retry_after', 30)),
            is_string($content) ? $content : null,
            $previous,
        );
    }
}
