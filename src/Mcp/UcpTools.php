<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp;

use Illuminate\Contracts\Container\Container;
use RefactorCircus\Barker\Domains\Discovery\Support\Surfaces;
use RefactorCircus\Barker\Mcp\Tools\GetProductTool;
use RefactorCircus\Barker\Mcp\Tools\LookupCatalogTool;
use RefactorCircus\Barker\Mcp\Tools\LookupLocationsTool;
use RefactorCircus\Barker\Mcp\Tools\SearchCatalogTool;
use RefactorCircus\Barker\Mcp\Tools\SearchLocationsTool;
use RefactorCircus\Barker\Mcp\Tools\UcpTool;

/**
 * The UCP tools Barker's MCP endpoint serves: the protocol's own flat,
 * snake_case operations, in this fixed order, each listed only while its
 * surface is on. They are not behind tool search: a UCP platform calls
 * them by their protocol names.
 */
final readonly class UcpTools
{
    /**
     * Every tool, in the order they are listed.
     *
     * @var list<class-string<UcpTool>>
     */
    public const array TOOLS = [
        SearchCatalogTool::class,
        LookupCatalogTool::class,
        GetProductTool::class,
        SearchLocationsTool::class,
        LookupLocationsTool::class,
    ];

    public function __construct(
        private Container $container,
        private Surfaces $surfaces,
    ) {}

    /**
     * The tools listed now, in order.
     *
     * @return list<UcpTool>
     */
    public function listed(): array
    {
        $tools = [];

        foreach (self::TOOLS as $class) {
            $tool = $this->container->make($class);

            if ($tool->listed($this->surfaces)) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * The listed tool of that name, or null.
     */
    public function find(string $name): ?UcpTool
    {
        foreach ($this->listed() as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }

        return null;
    }
}
