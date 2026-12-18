<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Tools;

use Illuminate\Container\Container;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Actions\GetProductAction;
use RefactorCircus\Barker\Domains\Catalog\Data\GetProductData;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;

/**
 * `get_product`: product detail over MCP, through the REST action.
 */
final class GetProductTool extends UcpTool
{
    public function operation(): Operation
    {
        return Operation::GetProduct;
    }

    protected function perform(array $input, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array
    {
        return Container::getInstance()->make(GetProductAction::class)->execute(GetProductData::from($input), $negotiated, $identity, $tokenPresented);
    }
}
