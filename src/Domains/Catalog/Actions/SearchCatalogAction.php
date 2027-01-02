<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Actions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Contracts\CatalogSource;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;
use RefactorCircus\Barker\Domains\Catalog\Data\ScreenedItem;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogSearchedActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogSearchingActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogSearchingFailedActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Support\CatalogPipeline;
use RefactorCircus\Barker\Domains\Catalog\Support\Cursor;
use RefactorCircus\Barker\Domains\Catalog\Support\ReadAhead;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * `search_catalog`: a page of products for a query or filters.
 *
 * Source pages are read ahead from the cursor's position until a page of
 * visible, priced, filtered products is full (`ReadAhead`), each source
 * page priced as one batch. Unpriced items go to `{ns}.resolve_pricing`.
 * The response is `{ucp, products, pagination: {has_next_page, cursor?},
 * messages?, actions?, policies?}`. A read action: no events, no
 * transaction.
 */
final class SearchCatalogAction extends Action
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
    protected function handle(SearchCatalogData $data, Negotiated $negotiated, ?Identity $identity = null, bool $tokenPresented = false): array
    {
        $actor = $identity?->user;

        CatalogSearchingActionEvent::dispatch($data, $actor);

        try {
            $response = $this->search($data, $negotiated, $identity, $tokenPresented);
        } catch (Throwable $exception) {
            CatalogSearchingFailedActionEvent::dispatch($exception, $data, $actor);

            throw $exception;
        }

        CatalogSearchedActionEvent::dispatch($data, is_array($response['products'] ?? null) ? count($response['products']) : 0, $actor);

        return $response;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProtocolErrorException
     */
    private function search(SearchCatalogData $data, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        if (! $data->hasInput()) {
            throw ProtocolErrorException::invalidRequest($this->pipeline->text('search_input_required'), '$.query');
        }

        $limit = min($data->limit(), max(1, (int) $this->config->get('barker.limits.page_size_max', 50)));
        $maxPage = max(1, (int) $this->config->get('barker.search.max_page', 100));
        $key = (string) $this->config->get('app.key', '');
        $currency = $data->context['currency'] ?? null;
        $fingerprint = Cursor::fingerprint($data->query, $data->filters, $limit, is_string($currency) ? $currency : null);
        $cursor = $data->cursor();
        $start = $cursor === null ? new Cursor(1, 0) : Cursor::decode($cursor, $fingerprint, $limit, $maxPage, $key);

        $run = $this->pipeline->begin(Operation::SearchCatalog, $negotiated, $identity, $tokenPresented, $data->filters, $data->context);
        $readAhead = (bool) $this->config->get('barker.search.read_ahead.enabled', true);

        $filled = ReadAhead::fill(
            fetch: fn (int $page): CatalogPage => $this->pipeline->fromSource(fn (): CatalogPage => $this->source->search($data, $page, $limit)),
            process: fn (array $items): array => $this->pipeline->screen($run, $items),
            keeps: fn (ScreenedItem $screened): bool => $screened->kept(),
            page: $start->page,
            offset: $start->offset,
            limit: $limit,
            maxPages: $readAhead ? max(1, (int) $this->config->get('barker.search.read_ahead.max_pages', 10)) : 1,
            maxSeconds: $readAhead ? max(0.0, (float) $this->config->get('barker.search.read_ahead.max_seconds', 5)) : INF,
            maxPage: $maxPage,
        );

        $rows = [];

        foreach ($filled['consumed'] as $screened) {
            if ($screened->kept()) {
                $rows[] = ['item' => $screened->item, 'variants' => $screened->variants];
            } elseif ($screened->status === ScreenedItem::UNPRICED) {
                $run->markUnpriced($screened->item);
            }
        }

        $products = $this->pipeline->present($run, $rows);
        $next = $filled['next'];
        $pagination = $next === null
            ? ['has_next_page' => false]
            : ['has_next_page' => true, 'cursor' => Cursor::encode($fingerprint, $next->page, $next->offset, $key)];

        return $this->pipeline->body($run, ['products' => $products, 'pagination' => $pagination], $products !== []);
    }
}
