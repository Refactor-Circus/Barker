<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Adapter;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use RefactorCircus\Barker\Mcp\Adapter\Methods\CallUcpTool;
use RefactorCircus\Barker\Mcp\Adapter\Methods\ListUcpTools;

/**
 * Barker's MCP server: the UCP MCP binding, served by `McpEndpoint` at
 * `mcp.web.route` (`ucp/mcp`) over `UcpHttpTransport`.
 *
 * It extends laravel/mcp's `Server` directly, never Keystone's, so no
 * other package's `McpHooks` tools or instructions reach the protocol
 * surface. It replaces two methods through `addMethod()`, laravel/mcp's
 * public extension point: `tools/list` (`ListUcpTools`, the UCP tools
 * with the release's schemas) and `tools/call` (`CallUcpTool`, which
 * answers a protocol failure with a JSON-RPC error carrying its UCP code
 * and `data`). `initialize`, `server/discover` and `ping` stay
 * laravel/mcp's. The instructions are translatable
 * (`barker::mcp.instructions`).
 */
#[Name('Barker')]
#[Version('0.1.0')]
final class BarkerServer extends Server
{
    protected function boot(): void
    {
        $this->addMethod('tools/list', ListUcpTools::class);
        $this->addMethod('tools/call', CallUcpTool::class);

        $instructions = __('barker::mcp.instructions');

        if (is_string($instructions)) {
            $this->instructions = $instructions;
        }
    }
}
