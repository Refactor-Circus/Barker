<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Tools;

use Illuminate\Container\Container;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Location\Actions\LookupLocationsAction;
use RefactorCircus\Barker\Domains\Location\Data\LookupLocationsData;

/**
 * `lookup_locations`: location lookup over MCP, through the REST action. Locations need no identity.
 */
final class LookupLocationsTool extends UcpTool
{
    public function operation(): Operation
    {
        return Operation::LookupLocations;
    }

    protected function perform(array $input, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        return Container::getInstance()->make(LookupLocationsAction::class)->execute(LookupLocationsData::from($input), $negotiated);
    }
}
