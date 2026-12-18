<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Data\Messages;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;

/**
 * The request's `filters`, applied after pricing:
 *
 * - `categories` match any of the item's category values;
 * - `price.min` / `price.max` compare the presented price, in
 *   `context.currency`. Without one they assume `currency`, with an
 *   `info` `filter_currency_assumed`; a currency outside `currencies`
 *   skips the price filter with a `warning` `filter_ignored`. Barker never
 *   converts, so a price in another currency does not match.
 *
 * Other filter keys are accepted and ignored.
 */
final readonly class CatalogFilters
{
    /**
     * @param  list<string>  $categories
     */
    public function __construct(
        public array $categories = [],
        public ?int $min = null,
        public ?int $max = null,
        public ?string $currency = null,
    ) {}

    /**
     * The validation rules of `filters` and `context`, shared by the
     * catalog operations' Data.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'filters' => ['sometimes', 'array'],
            'filters.categories' => ['sometimes', 'array'],
            'filters.categories.*' => ['string'],
            'filters.price' => ['sometimes', 'array'],
            'filters.price.min' => ['sometimes', 'integer', 'min:0'],
            'filters.price.max' => ['sometimes', 'integer', 'min:0'],
            'context' => ['sometimes', 'array'],
        ];
    }

    /**
     * The filters of a request, adding the messages they cause.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $context
     */
    public static function make(array $filters, array $context, Repository $config, Messages $messages): self
    {
        $categories = is_array($filters['categories'] ?? null) ? array_values(array_map(strval(...), array_filter($filters['categories'], is_string(...)))) : [];
        $price = is_array($filters['price'] ?? null) ? $filters['price'] : [];
        $min = is_numeric($price['min'] ?? null) ? (int) $price['min'] : null;
        $max = is_numeric($price['max'] ?? null) ? (int) $price['max'] : null;

        if ($min === null && $max === null) {
            return new self($categories);
        }

        $currency = is_string($context['currency'] ?? null) && $context['currency'] !== '' ? strtoupper($context['currency']) : null;

        if ($currency === null) {
            $default = $config->get('barker.currency', 'USD');
            $currency = is_string($default) && $default !== '' ? strtoupper($default) : 'USD';
            $messages->add(Message::info(self::text('filter_currency_assumed', $currency), 'filter_currency_assumed', '$.filters.price'));
        }

        $currencies = $config->get('barker.currencies', ['USD']);
        $currencies = is_array($currencies) ? array_map(fn (mixed $code): string => strtoupper(is_string($code) ? $code : ''), $currencies) : [];

        if (! in_array($currency, $currencies, true)) {
            $messages->add(Message::warning('filter_ignored', self::text('filter_ignored', $currency), '$.filters.price'));

            return new self($categories);
        }

        return new self($categories, $min, $max, $currency);
    }

    /**
     * Whether the item is in one of the requested categories (always,
     * when none were requested).
     */
    public function acceptsItem(CatalogItem $item): bool
    {
        return $this->categories === [] || array_intersect($this->categories, $item->categories) !== [];
    }

    /**
     * Whether a presented price passes the price filter (always, when
     * there is none).
     */
    public function acceptsPrice(Money $price): bool
    {
        if ($this->min === null && $this->max === null) {
            return true;
        }

        return $price->currency === $this->currency
            && ($this->min === null || $price->amount >= $this->min)
            && ($this->max === null || $price->amount <= $this->max);
    }

    private static function text(string $key, string $currency): string
    {
        $text = __('barker::catalog.'.$key, ['currency' => $currency]);

        return is_string($text) ? $text : $key;
    }
}
