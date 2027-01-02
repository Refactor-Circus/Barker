<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Actions;

use Closure;
use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\LookupCatalogData;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\ScreenedItem;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogLookedUpActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogLookingUpActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogLookingUpFailedActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Support\CatalogPipeline;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * `lookup_catalog`: products by identifier.
 *
 * - More than `limits.lookup_ids` distinct ids answer 400
 *   `request_too_large` before anything else runs.
 * - The ids are resolved in one `CatalogSource::resolve()` call; a product
 *   matched by several ids is returned once, each presented variant
 *   carrying the `inputs` that matched it (`featured` for a product id,
 *   `exact` for a variant id or SKU, `alias` for a superseded one).
 * - An unknown id adds an `info` `not_found`; a hidden or filtered-out
 *   product adds nothing; an unpriced one goes to `resolve_pricing`.
 *
 * Always 200, with no pagination. A read action.
 */
final class LookupCatalogAction extends Action
{
    public function __construct(
        private readonly CatalogSource $source,
        private readonly CatalogPipeline $pipeline,
        private readonly Repository $config,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws ProtocolErrorException
     */
    protected function handle(LookupCatalogData $data, Negotiated $negotiated, ?Identity $identity = null, bool $tokenPresented = false): array
    {
        $actor = $identity?->user;

        CatalogLookingUpActionEvent::dispatch($data, $actor);

        try {
            $response = $this->lookup($data, $negotiated, $identity, $tokenPresented);
        } catch (Throwable $exception) {
            CatalogLookingUpFailedActionEvent::dispatch($exception, $data, $actor);

            throw $exception;
        }

        CatalogLookedUpActionEvent::dispatch($data, is_array($response['products'] ?? null) ? count($response['products']) : 0, $actor);

        return $response;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProtocolErrorException
     */
    private function lookup(LookupCatalogData $data, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        $ids = $data->distinctIds();

        if (count($ids) > max(1, (int) $this->config->get('barker.limits.lookup_ids', 10))) {
            throw ProtocolErrorException::requestTooLarge(path: '$.ids');
        }

        $run = $this->pipeline->begin(Operation::LookupCatalog, $negotiated, $identity, $tokenPresented, $data->filters, $data->context);
        $resolved = $this->pipeline->fromSource(fn (): array => $this->source->resolve($ids));

        /** @var array<string, array{item: CatalogItem, inputs: list<array{id: string, variant: string|null, match: string}>}> $groups */
        $groups = [];

        foreach ($ids as $id) {
            $input = $resolved[$id] ?? null;

            if (! $input instanceof ResolvedInput) {
                $run->messages->add(Message::info($id, 'not_found'));

                continue;
            }

            $groups[$input->item->id] ??= ['item' => $input->item, 'inputs' => []];
            $groups[$input->item->id]['inputs'][] = ['id' => $id, 'variant' => $input->variantId, 'match' => $input->match];
        }

        $rows = [];
        $screened = $this->pipeline->screen($run, array_values(array_map(fn (array $group): CatalogItem => $group['item'], $groups)));

        foreach ($screened as $outcome) {
            $group = $groups[$outcome->item->id];

            if ($outcome->status === ScreenedItem::UNPRICED) {
                $run->markUnpriced($outcome->item);
            } elseif ($outcome->kept()) {
                $row = $this->correlate($outcome, $group['inputs'], $run->sheet->isPriced(...));

                if ($row === null) {
                    continue;
                }

                if ($row === false) {
                    $run->markUnpriced($outcome->item);

                    continue;
                }

                $rows[] = $row;
            }
        }

        $products = $this->pipeline->present($run, $rows);

        return $this->pipeline->body($run, ['products' => $products], $products !== []);
    }

    /**
     * The variants the inputs name among those kept, each with its
     * inputs, in the item's variant order. Null when the inputs name only
     * filtered-out variants; false when they name only unpriced ones.
     *
     * @param  list<array{id: string, variant: string|null, match: string}>  $inputs
     * @param  Closure(CatalogVariant): bool  $isPriced
     * @return array{item: CatalogItem, variants: list<CatalogVariant>, inputs: array<string, list<array{id: string, match: string}>>}|false|null
     */
    private function correlate(ScreenedItem $outcome, array $inputs, Closure $isPriced): array|false|null
    {
        $kept = [];

        foreach ($outcome->variants as $variant) {
            $kept[$variant->id] = $variant;
        }

        $featured = $outcome->variants[0]->id;
        $correlated = [];
        $unpriced = false;

        foreach ($inputs as $input) {
            $target = $input['variant'] ?? $featured;

            if (! isset($kept[$target])) {
                $variant = $outcome->item->variant($target);
                $unpriced = $unpriced || ($variant !== null && ! $isPriced($variant));

                continue;
            }

            $correlated[$target][] = ['id' => $input['id'], 'match' => $input['match']];
        }

        if ($correlated === []) {
            return $unpriced ? false : null;
        }

        $variants = array_values(array_filter($outcome->variants, fn (CatalogVariant $variant): bool => isset($correlated[$variant->id])));

        return ['item' => $outcome->item, 'variants' => $variants, 'inputs' => $correlated];
    }
}
