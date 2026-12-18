<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Tools;

use Illuminate\Container\Container;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Location\Actions\SearchLocationsAction;
use RefactorCircus\Barker\Domains\Location\Data\SearchLocationsData;

/**
 * `search_locations`: location search over MCP, through the REST action. Locations need no identity.
 */
final class SearchLocationsTool extends UcpTool
{
    public function operation(): Operation
    {
        return Operation::SearchLocations;
    }

    protected function perform(array $input, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        return Container::getInstance()->make(SearchLocationsAction::class)->execute(SearchLocationsData::from($input), $negotiated);
    }
}
