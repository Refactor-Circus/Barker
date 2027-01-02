<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Data\Envelope;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Data\Messages;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogVisibility;
use RefactorCircus\Barker\Domains\Catalog\Contracts\OptionSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\ConfigurationQuestion;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;
use RefactorCircus\Barker\Domains\Catalog\Data\ScreenedItem;
use RefactorCircus\Barker\Domains\Catalog\Data\VariantSelection;
use RefactorCircus\Barker\Domains\Discovery\Support\Surfaces;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Support\ScopePolicy;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\JsonPath;
use RefactorCircus\Keystone\Packages\PackageRegistry;
use Throwable;

/**
 * The steps every catalog operation shares, in order:
 *
 * 1. `begin()`: gate the operation's scope, decide the buyer, read the
 *    filters and the requested quantities;
 * 2. `screen()`: visibility, then one pricing (and availability) batch,
 *    then the filters, per batch of items;
 * 3. `present()`: quantity prices and configuration questions (one batch
 *    each), the presenter and the product extensions, disclosures;
 * 4. `body()`: `ucp`, the payload, then messages, actions (unpriced items
 *    under `{ns}.resolve_pricing`) and policies.
 */
final readonly class CatalogPipeline
{
    public function __construct(
        private ScopePolicy $scopes,
        private CatalogVisibility $visibility,
        private Pricer $pricer,
        private OptionSource $options,
        private CatalogExtensions $extensions,
        private ProductPresenter $presenter,
        private Surfaces $surfaces,
        private Barker $barker,
        private Repository $config,
        private PackageRegistry $packages,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $context
     *
     * @throws ProtocolErrorException `identity_required`, `insufficient_scope` or `invalid_request`
     */
    public function begin(Operation $operation, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented, array $filters, array $context): CatalogRun
    {
        $scope = $operation->scope()->value ?? '';
        $namespace = $this->barker->extensionNamespace();
        $quantities = $operation === Operation::SearchCatalog ? [] : $this->quantities($context, $namespace);

        $this->scopes->gate($identity, $scope, $tokenPresented);

        $messages = new Messages;
        $sheet = new PriceSheet($this->scopes->buyer($identity, $scope), CarbonImmutable::now('UTC'));

        return new CatalogRun(
            $operation,
            $negotiated,
            $identity,
            $sheet,
            CatalogFilters::make($filters, $context, $this->config, $messages),
            $messages,
            $namespace,
            $quantities,
            $context,
        );
    }

    /**
     * Run a call into the catalog source; any failure answers 503
     * `catalog_unavailable`.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     *
     * @throws ProtocolErrorException
     */
    public function fromSource(Closure $call): mixed
    {
        try {
            return $call();
        } catch (ProtocolErrorException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $content = __('barker::catalog.catalog_unavailable');

            throw ProtocolErrorException::unavailable('catalog_unavailable', $this->retryAfter(), is_string($content) ? $content : null, $exception);
        }
    }

    /**
     * The items the caller may see, in order.
     *
     * @param  list<CatalogItem>  $items
     * @return list<CatalogItem>
     */
    public function visible(CatalogRun $run, array $items): array
    {
        return $items === [] ? [] : $this->visibility->visible($items, $run->identity?->user);
    }

    /**
     * Price the items as one batch.
     *
     * @param  list<CatalogItem>  $items
     *
     * @throws ProtocolErrorException `pricing_unavailable` or `availability_unavailable`
     */
    public function price(CatalogRun $run, array $items): void
    {
        $this->pricer->price($items, $run->sheet);
    }

    /**
     * Visibility, pricing and filters over one batch: one outcome per item,
     * in order.
     *
     * @param  list<CatalogItem>  $items
     * @return list<ScreenedItem>
     *
     * @throws ProtocolErrorException `pricing_unavailable` or `availability_unavailable`
     */
    public function screen(CatalogRun $run, array $items): array
    {
        $visible = $this->visible($run, $items);
        $this->price($run, $visible);
        $visibleIds = array_flip(array_map(fn (CatalogItem $item): string => $item->id, $visible));
        $screened = [];

        foreach ($items as $item) {
            if (! isset($visibleIds[$item->id])) {
                $screened[] = new ScreenedItem($item, ScreenedItem::HIDDEN);

                continue;
            }

            $priced = array_values(array_filter($item->variants, $run->sheet->isPriced(...)));

            if ($priced === []) {
                $screened[] = new ScreenedItem($item, ScreenedItem::UNPRICED);

                continue;
            }

            $passing = $this->filter($run, $item, $priced);
            $screened[] = new ScreenedItem($item, $passing === [] ? ScreenedItem::FILTERED : ScreenedItem::KEPT, $passing);
        }

        return $screened;
    }

    /**
     * The variants that pass the request's filters: none when the item is
     * outside the requested categories.
     *
     * @param  list<CatalogVariant>  $variants  priced variants
     * @return list<CatalogVariant>
     */
    public function filter(CatalogRun $run, CatalogItem $item, array $variants): array
    {
        if (! $run->filters->acceptsItem($item)) {
            return [];
        }

        return array_values(array_filter(
            $variants,
            fn (CatalogVariant $variant): bool => ($price = $run->sheet->priceOf($variant)) !== null && $run->filters->acceptsPrice($price),
        ));
    }

    /**
     * Present the kept rows: quantity prices and configuration questions
     * in one batch each, then each product with its extensions, at
     * `$.products[i]` (or `$.product` for a single product).
     *
     * @param  list<array{item: CatalogItem, variants: list<CatalogVariant>, inputs?: array<string, list<array{id: string, match: string}>>, selection?: VariantSelection}>  $rows
     * @return list<array<string, mixed>>
     */
    public function present(CatalogRun $run, array $rows, bool $single = false): array
    {
        $this->quantityPrices($run, $rows);
        [$questions, $configurationFailed] = $this->questions($rows);
        $products = [];
        $disclosed = [];

        foreach ($rows as $index => $row) {
            $item = $row['item'];
            $path = $single ? '$.product' : '$.products['.$index.']';
            $result = $this->extensions->run($this->context($run, $item, $row['variants'], $path, $questions[$item->id] ?? null, $configurationFailed));

            $products[] = $this->presenter->present(
                $item,
                $row['variants'],
                $run->sheet,
                $row['inputs'] ?? [],
                $row['selection'] ?? null,
                $result->metadata,
                $result->variantMetadata,
            );

            foreach ($result->messages as $message) {
                $run->messages->add($message);
            }

            foreach ($result->policies as $policy) {
                $run->addPolicy($policy);
            }

            foreach (array_keys($row['variants']) as $variantIndex) {
                $disclosed[] = $path.'.variants['.$variantIndex.']';
            }
        }

        $this->disclose($run, $disclosed);

        return $products;
    }

    /**
     * The response body: `ucp`, the payload, then `messages`, `actions`
     * and `policies` when there are any.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function body(CatalogRun $run, array $payload, bool $presentedAny): array
    {
        $actions = $this->unpricedActions($run);

        if ($run->buyer() === null && ($presentedAny || $actions !== []) && $this->identityOptional()) {
            $run->messages->add(Message::info($this->text('identity_optional'), 'identity_optional'));
        }

        $body = ['ucp' => $run->negotiated->responseUcp(), ...$payload];

        if (! $run->messages->isEmpty()) {
            $body['messages'] = $run->messages->toArray();
        }

        if ($actions !== []) {
            $body['actions'] = $actions;
        }

        if ($run->policies !== []) {
            $body['policies'] = $run->policies;
        }

        return $body;
    }

    /**
     * A 200 error result (`error_response.json`) for the operation, such
     * as get_product's `not_found`, with the operation's capability in
     * `ucp`.
     *
     * @return array<string, mixed>
     */
    public function errorBody(Negotiated $negotiated, Message $error, ?Messages $messages = null, ?string $continueUrl = null): array
    {
        return Envelope::fromMessages(
            [$error, ...($messages?->all() ?? [])],
            $continueUrl,
            ['capabilities' => $negotiated->responseUcp()['capabilities']],
        );
    }

    /**
     * @param  array<string, string>  $replace
     */
    public function text(string $key, array $replace = []): string
    {
        $text = __('barker::catalog.'.$key, $replace);

        return is_string($text) ? $text : $key;
    }

    /**
     * `{ns}.resolve_pricing` instances for the unpriced items, plus a
     * `pricing_unavailable` warning pointing at each.
     *
     * @return array<string, list<array{id: string, config: array{product_id: string, reason: string}}>>
     */
    private function unpricedActions(CatalogRun $run): array
    {
        if ($run->unpriced === []) {
            return [];
        }

        $type = $run->namespace.'.resolve_pricing';
        $reason = $run->buyer() === null ? 'public_price_unavailable' : 'account_price_unavailable';
        $instances = [];

        foreach (array_values($run->unpriced) as $index => $item) {
            $instances[] = ['id' => $item->id, 'config' => ['product_id' => $item->id, 'reason' => $reason]];
            $run->messages->add(Message::warning(
                'pricing_unavailable',
                $this->text('pricing_unavailable', ['id' => $item->id]),
                '$.actions'.JsonPath::segment($type).'['.$index.']',
            ));
        }

        return [$type => $instances];
    }

    /**
     * Public prices carry the disclosure policy when it is on: a
     * `disclosure` warning per priced variant and one policy entry.
     *
     * @param  list<string>  $paths
     */
    private function disclose(CatalogRun $run, array $paths): void
    {
        if ($run->buyer() !== null || $paths === [] || ! $this->packages->get('barker')->active('price-disclosure')) {
            return;
        }

        $policy = $this->config->get('barker.catalog.public_price_disclosure.policy', 'public_pricing');
        $type = $run->namespace.'.policy.'.(is_string($policy) && $policy !== '' ? $policy : 'public_pricing');
        $description = $this->config->get('barker.catalog.public_price_disclosure.description');
        $description = is_string($description) && $description !== '' ? $description : $this->text('public_price_disclosure');

        foreach ($paths as $path) {
            $run->messages->add(Message::warning($type, $description, $path, 'disclosure'));
        }

        $run->addPolicy(['type' => $type, 'description' => ['plain' => $description], 'applies_to' => $paths]);
    }

    /**
     * @param  list<array{item: CatalogItem, variants: list<CatalogVariant>, inputs?: array<string, list<array{id: string, match: string}>>, selection?: VariantSelection}>  $rows
     */
    private function quantityPrices(CatalogRun $run, array $rows): void
    {
        if ($run->quantities === [] || $rows === [] || ! $this->packages->get('barker')->active('quantity-pricing')) {
            return;
        }

        if ($run->buyer() === null) {
            $run->messages->add(Message::info($this->text('quantity_pricing_requires_account'), $run->namespace.'.quantity_pricing_requires_account'));

            return;
        }

        $variants = [];

        foreach ($rows as $row) {
            if (! $row['item']->requiresConfiguration) {
                $variants = [...$variants, ...$row['variants']];
            }
        }

        $this->pricer->quantities($variants, $run->quantities, $run->sheet);
    }

    /**
     * @param  list<array{item: CatalogItem, variants: list<CatalogVariant>, inputs?: array<string, list<array{id: string, match: string}>>, selection?: VariantSelection}>  $rows
     * @return array{0: array<string, list<ConfigurationQuestion>>, 1: bool}
     */
    private function questions(array $rows): array
    {
        if (! $this->packages->get('barker')->active('configuration')) {
            return [[], false];
        }

        $items = [];

        foreach ($rows as $row) {
            if ($row['item']->requiresConfiguration) {
                $items[] = $row['item'];
            }
        }

        if ($items === []) {
            return [[], false];
        }

        try {
            $questions = $this->options->questionsFor($items);
        } catch (Throwable $exception) {
            report($exception);

            return [[], true];
        }

        $known = [];

        foreach ($questions as $itemId => $list) {
            $known[(string) $itemId] = $list;
        }

        return [$known, false];
    }

    /**
     * @param  list<CatalogVariant>  $variants
     * @param  list<ConfigurationQuestion>|null  $questions
     */
    private function context(CatalogRun $run, CatalogItem $item, array $variants, string $path, ?array $questions, bool $configurationFailed): ProductContext
    {
        $ids = array_flip(array_map(fn (CatalogVariant $variant): string => $variant->id, $variants));
        $quantityPrices = [];

        foreach ($run->sheet->quantityPrices as $quantity => $prices) {
            $quantityPrices[$quantity] = array_intersect_key($prices, $ids);
        }

        return new ProductContext(
            item: $item,
            variants: $variants,
            path: $path,
            namespace: $run->namespace,
            operation: $run->operation,
            buyer: $run->buyer(),
            basis: $run->sheet->basis(),
            observedAt: $run->sheet->observedAt,
            prices: array_intersect_key($run->sheet->prices, $ids),
            listPrices: array_intersect_key($run->sheet->listPrices, $ids),
            availability: array_intersect_key($run->sheet->availability, $ids),
            quantityPrices: $quantityPrices,
            failedQuantities: $run->sheet->failedQuantities,
            requestedQuantities: $run->quantities,
            questions: $questions,
            configurationFailed: $configurationFailed,
            context: $run->context,
        );
    }

    /**
     * The requested `context["{ns}.quantities"]` while quantity pricing is
     * on: one to three distinct integers from 1 to 10,000.
     *
     * @param  array<string, mixed>  $context
     * @return list<int>
     *
     * @throws ProtocolErrorException `invalid_request`
     */
    private function quantities(array $context, string $namespace): array
    {
        $key = $namespace.'.quantities';

        if (! array_key_exists($key, $context) || ! $this->packages->get('barker')->active('quantity-pricing')) {
            return [];
        }

        $quantities = $context[$key];
        $valid = is_array($quantities) && array_is_list($quantities) && count($quantities) >= 1 && count($quantities) <= 3
            && count(array_unique($quantities, SORT_REGULAR)) === count($quantities);

        foreach ($valid ? $quantities : [] as $quantity) {
            $valid = $valid && is_int($quantity) && $quantity >= 1 && $quantity <= 10_000;
        }

        if (! $valid) {
            throw ProtocolErrorException::invalidRequest($this->text('invalid_quantities'), '$.context'.JsonPath::segment($key));
        }

        /** @var list<int> $quantities */
        return $quantities;
    }

    private function identityOptional(): bool
    {
        return $this->surfaces->identityLinking() && (bool) $this->config->get('barker.identity.optional_message', true);
    }

    private function retryAfter(): int
    {
        return max(1, (int) $this->config->get('barker.errors.retry_after', 30));
    }
}
