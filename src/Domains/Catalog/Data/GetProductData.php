<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use RefactorCircus\Barker\Domains\Catalog\Support\CatalogFilters;
use RefactorCircus\Keystone\Data\Data;

/**
 * Input of `GetProductAction` (`get_product_request`): a product or
 * variant id, the buyer's option selections (each name once), the
 * relaxation preferences, filters and context.
 */
final readonly class GetProductData extends Data
{
    /**
     * @param  list<array{name: string, label: string, id?: string}>  $selected
     * @param  list<string>  $preferences
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $signals
     * @param  array<string, mixed>  $attribution
     */
    public function __construct(
        public string $id,
        public array $selected = [],
        public array $preferences = [],
        public array $filters = [],
        public array $context = [],
        public array $signals = [],
        public array $attribution = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'id' => ['required', 'string', 'max:255'],
            'selected' => ['sometimes', 'array'],
            'selected.*' => ['array'],
            'selected.*.name' => ['required', 'string', 'distinct'],
            'selected.*.label' => ['required', 'string'],
            'selected.*.id' => ['sometimes', 'string'],
            'preferences' => ['sometimes', 'array'],
            'preferences.*' => ['string'],
            ...CatalogFilters::rules(),
            'signals' => ['sometimes', 'array'],
            'attribution' => ['sometimes', 'array'],
        ];
    }

    /**
     * The selections as options, in request order.
     *
     * @return list<SelectedOption>
     */
    public function selectedOptions(): array
    {
        return array_map(
            fn (array $selection): SelectedOption => new SelectedOption($selection['name'], $selection['label'], $selection['id'] ?? null),
            $this->selected,
        );
    }
}
