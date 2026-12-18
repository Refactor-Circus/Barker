<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp;

use Laravel\Mcp\Server as McpServer;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use RefactorCircus\Barker\Mcp\Methods\CallUcpTool;
use RefactorCircus\Barker\Mcp\Tools\GetProductTool;
use RefactorCircus\Barker\Mcp\Tools\LookupCatalogTool;
use RefactorCircus\Barker\Mcp\Tools\LookupLocationsTool;
use RefactorCircus\Barker\Mcp\Tools\SearchCatalogTool;
use RefactorCircus\Barker\Mcp\Tools\SearchLocationsTool;
use RefactorCircus\Keystone\Mcp\Server;

/**
 * Barker's MCP server: the UCP MCP binding, served at `mcp.web.route`
 * (`ucp/mcp`).
 *
 * The tools are the protocol's own flat, snake_case operations, in this
 * fixed order, each listed only while its surface is on. They are not
 * behind tool search: a UCP platform calls them by their protocol names.
 *
 * Keystone's `McpHooks` do not apply: the tool list and instructions are
 * the protocol surface's own.
 *
 * `tools/call` is `CallUcpTool`, not laravel/mcp's, so a protocol failure
 * answers a JSON-RPC error with its UCP code and `data` (laravel/mcp turns
 * a tool's exception into an `isError` result). The instructions are
 * translatable (`barker::mcp.instructions`).
 */
#[Name('Barker')]
#[Version('0.1.0')]
final class BarkerServer extends Server
{
    /**
     * Every tool, in the order they are listed.
     *
     * @var list<class-string<Tool>>
     */
    public const array TOOLS = [
        SearchCatalogTool::class,
        LookupCatalogTool::class,
        GetProductTool::class,
        SearchLocationsTool::class,
        LookupLocationsTool::class,
    ];

    /**
     * @var array<int, class-string<Tool>>
     */
    protected array $tools = self::TOOLS;

    /**
     * The context with exactly the declared tools and Barker's own
     * instructions: the protocol surface is fixed, so the tools and
     * instructions other packages add to every server through Keystone's
     * `McpHooks` (such as Keen's history tool) are not served here.
     */
    public function createContext(): ServerContext
    {
        $instructions = __('barker::mcp.instructions');

        if (is_string($instructions)) {
            $this->instructions = $instructions;
        }

        return McpServer::createContext();
    }

    protected function boot(): void
    {
        $this->addMethod('tools/call', CallUcpTool::class);
    }
}
