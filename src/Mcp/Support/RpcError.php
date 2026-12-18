<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * The JSON-RPC error of a UCP protocol failure on the MCP endpoint:
 *
 *     {"jsonrpc": "2.0", "id": …, "error": {"code": -32000, "message": "…",
 *      "data": {"code": "rate_limited", "content": "…", "retry_after": 30}}}
 *
 * `message` repeats `data.content`; invalid params (-32602) add
 * `data.messages`, one UCP error message per field with its RFC 9535
 * path. The HTTP status and headers are the failure's own.
 */
final class RpcError
{
    /**
     * The error's `data`.
     *
     * @param  list<array<string, string>>|null  $messages  the messages to carry instead of the error's own
     * @return array<string, mixed>
     */
    public static function data(ProtocolErrorException $error, ?array $messages = null): array
    {
        $data = $error->rpcData();

        if ($error->rpcCode === ProtocolErrorException::RPC_INVALID_PARAMS) {
            $data['messages'] = $messages ?? [$error->toMessage()->toArray()];
        }

        return $data;
    }

    /**
     * The whole JSON-RPC error response, for a failure no JSON-RPC method
     * answered (the middleware in front of the endpoint).
     */
    public static function response(Request $request, ProtocolErrorException $error): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => self::requestId($request),
            'error' => ['code' => $error->rpcCode, 'message' => $error->content(), 'data' => self::data($error)],
        ], $error->status, $error->responseHeaders());
    }

    /**
     * The JSON-RPC id of the request body, or null when it has none.
     */
    public static function requestId(Request $request): int|string|null
    {
        $body = json_decode((string) $request->getContent(), true);
        $id = is_array($body) ? ($body['id'] ?? null) : null;

        return is_int($id) || is_string($id) ? $id : null;
    }
}
