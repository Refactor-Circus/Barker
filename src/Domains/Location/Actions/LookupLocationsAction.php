<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Actions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Data\Messages;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Barker\Domains\Location\Data\Location;
use RefactorCircus\Barker\Domains\Location\Data\LookupLocationsData;
use RefactorCircus\Barker\Domains\Location\Events\LocationsLookedUpActionEvent;
use RefactorCircus\Barker\Domains\Location\Events\LocationsLookingUpActionEvent;
use RefactorCircus\Barker\Domains\Location\Events\LocationsLookingUpFailedActionEvent;
use RefactorCircus\Barker\Domains\Location\Support\LocationMatcher;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * `lookup_locations`: the locations the ids resolve to, refined by the
 * criteria, in source order. Each carries `inputs: [{id}]` with every
 * request id that resolved to it, exactly as supplied.
 *
 * Ids are deduplicated first. Past `limits.location_ids` distinct ids,
 * the first ones are processed and an info `batch_limit_applied` says how
 * many were not; the rest are neither evaluated nor reported. An id that
 * does not resolve gets an info `not_found` whose content is the id. A
 * location that fails a criterion is left out without a message.
 */
final class LookupLocationsAction extends Action
{
    public function __construct(
        private readonly LocationSource $source,
        private readonly LocationMatcher $matcher,
        private readonly Repository $config,
    ) {}

    /**
     * @return array{ucp: array<string, mixed>, locations: list<array<string, mixed>>, messages?: list<array<string, string>>}
     */
    protected function handle(LookupLocationsData $data, Negotiated $negotiated): array
    {
        LocationsLookingUpActionEvent::dispatch($data);

        try {
            $response = $this->lookup($data, $negotiated);
        } catch (Throwable $exception) {
            LocationsLookingUpFailedActionEvent::dispatch($exception, $data);

            throw $exception;
        }

        LocationsLookedUpActionEvent::dispatch($data, count($response['locations']));

        return $response;
    }

    /**
     * @return array{ucp: array<string, mixed>, locations: list<array<string, mixed>>, messages?: list<array<string, string>>}
     */
    private function lookup(LookupLocationsData $data, Negotiated $negotiated): array
    {
        $messages = new Messages;
        $ids = $data->distinctIds();
        $max = $this->maxIds();

        if (count($ids) > $max) {
            $messages->add(Message::info((string) __('barker::location.batch_limit_applied', [
                'max' => $max,
                'total' => count($ids),
                'skipped' => count($ids) - $max,
            ]), 'batch_limit_applied'));

            $ids = array_slice($ids, 0, $max);
        }

        /** @var array<string, array{location: Location, inputs: list<array{id: string}>}> $resolved */
        $resolved = [];

        foreach ($this->source->find($ids) as $input => $location) {
            $resolved[$location->id] ??= ['location' => $location, 'inputs' => []];
            $resolved[$location->id]['inputs'][] = ['id' => (string) $input];
        }

        $found = array_merge(...array_map(fn (array $entry): array => array_column($entry['inputs'], 'id'), array_values($resolved)));

        foreach ($ids as $id) {
            if (! in_array($id, $found, true)) {
                $messages->add(Message::info($id, 'not_found'));
            }
        }

        $locations = [];

        foreach ($resolved as $entry) {
            if ($this->matcher->matches($entry['location'], $data->criteria)) {
                $locations[] = ['id' => $entry['location']->id, 'inputs' => $entry['inputs'], ...$entry['location']->toArray()];
            }
        }

        $response = ['ucp' => $negotiated->responseUcp(), 'locations' => $locations];

        if (! $messages->isEmpty()) {
            $response['messages'] = $messages->toArray();
        }

        return $response;
    }

    private function maxIds(): int
    {
        $max = $this->config->get('barker.limits.location_ids', 50);

        return is_numeric($max) && (int) $max >= 1 ? (int) $max : 50;
    }
}
