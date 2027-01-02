<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Actions;

use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\GetProductData;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Events\ProductShowingActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\ProductShowingFailedActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\ProductShownActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Support\CatalogPipeline;
use RefactorCircus\Barker\Domains\Catalog\Support\VariantSelector;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * `get_product`: one product with its effective option selection.
 *
 * - A product id returns the featured variant and the variants matching
 *   the selection; a variant id puts that variant first and its options
 *   replace `selected`. The selection relaxes per `VariantSelector`.
 * - `product.selected` and the option values' `available` / `exists` are
 *   relative to the effective selection. Filters apply after selection.
 * - An unknown, hidden or filtered-out id answers 200 with
 *   `ucp.status: "error"` and an `unrecoverable` `not_found`; a product
 *   with no price for this caller answers the same way with
 *   `pricing_unavailable` (`get_product_response` requires a priced
 *   product, and the error envelope carries no actions).
 *
 * A read action.
 */
final class GetProductAction extends Action
{
    public function __construct(
        private readonly CatalogSource $source,
        private readonly CatalogPipeline $pipeline,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws ProtocolErrorException
     */
    protected function handle(GetProductData $data, Negotiated $negotiated, ?Identity $identity = null, bool $tokenPresented = false): array
    {
        $actor = $identity?->user;

        ProductShowingActionEvent::dispatch($data, $actor);

        try {
            $response = $this->product($data, $negotiated, $identity, $tokenPresented);
        } catch (Throwable $exception) {
            ProductShowingFailedActionEvent::dispatch($exception, $data, $actor);

            throw $exception;
        }

        ProductShownActionEvent::dispatch($data, isset($response['product']), $actor);

        return $response;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProtocolErrorException
     */
    private function product(GetProductData $data, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        $run = $this->pipeline->begin(Operation::GetProduct, $negotiated, $identity, $tokenPresented, $data->filters, $data->context);
        $resolved = $this->pipeline->fromSource(fn (): array => $this->source->resolve([$data->id]))[$data->id] ?? null;
        $item = $resolved instanceof ResolvedInput ? ($this->pipeline->visible($run, [$resolved->item])[0] ?? null) : null;

        if (! $resolved instanceof ResolvedInput || $item === null) {
            return $this->notFound($negotiated, $data->id);
        }

        $this->pipeline->price($run, [$item]);

        $selection = VariantSelector::select(
            $item,
            $data->selectedOptions(),
            $data->preferences,
            $run->sheet->isPriced(...),
            $run->sheet->isPurchasable(...),
            $resolved->match === ResolvedInput::FEATURED ? null : $resolved->variantId,
        );

        if ($selection->variants === []) {
            return $this->pipeline->errorBody(
                $negotiated,
                Message::error('pricing_unavailable', $this->pipeline->text('product_unpriced'), ProtocolErrorException::REQUIRES_BUYER_REVIEW),
                continueUrl: $negotiated->continueUrl,
            );
        }

        $variants = $this->pipeline->filter($run, $item, $selection->variants);

        if ($variants === []) {
            return $this->notFound($negotiated, $data->id);
        }

        $products = $this->pipeline->present($run, [['item' => $item, 'variants' => $variants, 'selection' => $selection]], single: true);

        return $this->pipeline->body($run, ['product' => $products[0]], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function notFound(Negotiated $negotiated, string $id): array
    {
        return $this->pipeline->errorBody(
            $negotiated,
            Message::error('not_found', $this->pipeline->text('not_found', ['id' => $id]), ProtocolErrorException::UNRECOVERABLE),
        );
    }
}
