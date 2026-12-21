<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use RefactorCircus\Barker\Data\Messages;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;

/**
 * The state of one catalog operation: who is asking, what negotiation
 * agreed, the filters, what pricing found, and the messages, unpriced
 * items and policies gathered on the way to the response.
 */
final class CatalogRun
{
    /**
     * Items with no price for this caller, by id, in the order met.
     *
     * @var array<string, CatalogItem>
     */
    public private(set) array $unpriced = [];

    /**
     * @var list<array<string, mixed>>
     */
    public private(set) array $policies = [];

    /**
     * @param  list<int>  $quantities  the requested `{ns}.quantities`, validated
     * @param  array<string, mixed>  $context  the request's `context`
     */
    public function __construct(
        public readonly Operation $operation,
        public readonly Negotiated $negotiated,
        public readonly ?Identity $identity,
        public readonly PriceSheet $sheet,
        public readonly CatalogFilters $filters,
        public readonly Messages $messages,
        public readonly string $namespace,
        public readonly array $quantities = [],
        public readonly array $context = [],
    ) {}

    public function buyer(): ?Buyer
    {
        return $this->sheet->buyer;
    }

    public function markUnpriced(CatalogItem $item): void
    {
        $this->unpriced[$item->id] ??= $item;
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    public function addPolicy(array $policy): void
    {
        $this->policies[] = $policy;
    }
}
