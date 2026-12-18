<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Tools;

use Illuminate\Container\Container;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Actions\LookupCatalogAction;
use RefactorCircus\Barker\Domains\Catalog\Data\LookupCatalogData;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;

/**
 * `lookup_catalog`: catalog lookup over MCP, through the REST action.
 */
final class LookupCatalogTool extends UcpTool
{
    public function operation(): Operation
    {
        return Operation::LookupCatalog;
    }

    protected function perform(array $input, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        return Container::getInstance()->make(LookupCatalogAction::class)->execute(LookupCatalogData::from($input), $negotiated, $identity, $tokenPresented);
    }
}
