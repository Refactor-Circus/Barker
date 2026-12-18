<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Tools;

use Illuminate\Container\Container;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Actions\SearchCatalogAction;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;

/**
 * `search_catalog`: catalog search over MCP, through the REST action.
 */
final class SearchCatalogTool extends UcpTool
{
    public function operation(): Operation
    {
        return Operation::SearchCatalog;
    }

    protected function perform(array $input, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        return Container::getInstance()->make(SearchCatalogAction::class)->execute(SearchCatalogData::from($input), $negotiated, $identity, $tokenPresented);
    }
}
