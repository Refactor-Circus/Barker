<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Actions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\Data\SearchLocationsData;
use RefactorCircus\Barker\Domains\Location\Events\LocationsSearchedActionEvent;
use RefactorCircus\Barker\Domains\Location\Events\LocationsSearchingActionEvent;
use RefactorCircus\Barker\Domains\Location\Events\LocationsSearchingFailedActionEvent;
use RefactorCircus\Barker\Domains\Location\Support\LocationCursor;
use RefactorCircus\Barker\Domains\Location\Support\LocationMatcher;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * `search_locations`: the source's locations, in its order, that match the
 * query text and every criterion, one page at a time.
 *
 * The page size is `pagination.limit` (default `search.default_limit`),
 * capped at `limits.page_size_max`. The response is
 * `{ucp, locations, pagination{has_next_page, cursor?, total_count}}`.
 */
final class SearchLocationsAction extends Action
{
    public function __construct(
        private readonly LocationSource $source,
        private readonly LocationMatcher $matcher,
        private readonly LocationCursor $cursor,
        private readonly Repository $config,
    ) {}

    /**
     * @return array{ucp: array<string, mixed>, locations: list<array<string, mixed>>, pagination: array{has_next_page: bool, cursor?: string, total_count: int}}
     *
     * @throws ProtocolErrorException `invalid_cursor`
     */
    protected function handle(SearchLocationsData $data, Negotiated $negotiated): array
    {
        LocationsSearchingActionEvent::dispatch($data);

        try {
            $response = $this->search($data, $negotiated);
        } catch (Throwable $exception) {
            LocationsSearchingFailedActionEvent::dispatch($exception, $data);

            throw $exception;
        }

        LocationsSearchedActionEvent::dispatch($data, count($response['locations']));

        return $response;
    }

    /**
     * @return array{ucp: array<string, mixed>, locations: list<array<string, mixed>>, pagination: array{has_next_page: bool, cursor?: string, total_count: int}}
     *
     * @throws ProtocolErrorException `invalid_cursor`
     */
    private function search(SearchLocationsData $data, Negotiated $negotiated): array
    {
        $fingerprint = LocationCursor::fingerprint(['query' => $data->query, ...$data->criteria->fingerprint()]);
        $offset = $data->cursor === null ? 0 : $this->cursor->decode($data->cursor, $fingerprint);
        $limit = min($data->limit ?? $this->setting('barker.search.default_limit', 10), $this->setting('barker.limits.page_size_max', 50));

        $matches = array_values(array_filter(
            $this->source->all(),
            fn (Location $location): bool => $this->matcher->matchesQuery($location, $data->query)
                && $this->matcher->matches($location, $data->criteria),
        ));

        $page = array_slice($matches, $offset, $limit);
        $next = $offset + $limit;
        $pagination = ['has_next_page' => $next < count($matches)];

        if ($pagination['has_next_page']) {
            $pagination['cursor'] = $this->cursor->encode($next, $fingerprint);
        }

        $pagination['total_count'] = count($matches);

        return [
            'ucp' => $negotiated->responseUcp(),
            'locations' => array_map(fn (Location $location): array => $location->toArray(), $page),
            'pagination' => $pagination,
        ];
    }

    private function setting(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }
}
