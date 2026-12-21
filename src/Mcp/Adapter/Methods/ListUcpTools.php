<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Adapter\Methods;

use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use RefactorCircus\Barker\Mcp\Tools\UcpTool;
use RefactorCircus\Barker\Mcp\UcpTools;

/**
 * `tools/list` on Barker's server: every listed UCP tool, in order, in
 * one page, each exactly its `UcpTool::definition()` (the OpenRPC params
 * as `inputSchema`, the result as `outputSchema`). There are five tools
 * at most, so a `cursor` is ignored.
 */
final readonly class ListUcpTools implements Method
{
    public function __construct(private UcpTools $tools) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, [
            'tools' => array_map(fn (UcpTool $tool): array => $tool->definition(), $this->tools->listed()),
        ]);
    }
}
