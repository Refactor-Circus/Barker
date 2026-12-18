<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp;

use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * One MCP request's outcome, for the transport that answers it: the UCP
 * operation `tools/call` ran, and the protocol failure it answered with.
 *
 * The transport sets the HTTP status and headers of a failure from it
 * (UCP maps each failure to its own status: 401, 403, 422, 424, 429,
 * 503, ...), and signs the response of an operation listed in
 * `signatures.responses`. Bound scoped: one per request.
 */
final class McpExchange
{
    /**
     * The operation `tools/call` ran, null for any other method.
     */
    public private(set) ?Operation $operation = null;

    /**
     * The protocol failure the request answered with, if any.
     */
    public private(set) ?ProtocolErrorException $failure = null;

    public function operation(Operation $operation): self
    {
        $this->operation = $operation;

        return $this;
    }

    public function failure(ProtocolErrorException $failure): self
    {
        $this->failure = $failure;

        return $this;
    }
}
