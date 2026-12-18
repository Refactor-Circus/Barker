<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * `barker.mcp-status`: the HTTP status UCP requires alongside each
 * JSON-RPC error on the MCP route.
 *
 * laravel/mcp answers every JSON-RPC error with HTTP 400 (404 for -32601,
 * 500 for -32603), but UCP maps each failure to its own status: 401, 403,
 * 422, 424, 429, 503. `CallUcpTool` records the failure on the request
 * (`remember()`), and this middleware puts its status and headers
 * (`WWW-Authenticate`, `Retry-After`) on the response.
 *
 * Failures of the middleware inside it (`barker.identity`,
 * `barker.throttle`) become the same JSON-RPC errors: code, message, and
 * `data: {code, content, continue_url?, retry_after?}`, with the request's
 * JSON-RPC id. Put it right after `barker.http:mcp`.
 */
final class McpStatus
{
    /**
     * The request attribute holding the failure's status and headers.
     */
    public const string ATTRIBUTE = 'barker.mcp_status';

    public function __construct(private readonly ExceptionHandler $handler) {}

    /**
     * Record the protocol failure a JSON-RPC error answers, for the
     * middleware to set its HTTP status and headers.
     */
    public static function remember(Request $request, ProtocolErrorException $error): void
    {
        $request->attributes->set(self::ATTRIBUTE, ['status' => $error->status, 'headers' => $error->responseHeaders()]);
    }

    /**
     * The JSON-RPC `error.data` of a protocol failure. Invalid params
     * (-32602) also carry the UCP `messages`, each with its RFC 9535 path.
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

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        try {
            $response = $next($request);
        } catch (Throwable $throwable) {
            return $this->error($request, $throwable, report: true);
        }

        if (! $response instanceof SymfonyResponse) {
            return $this->error($request, ProtocolErrorException::internal(), report: false);
        }

        $exception = $this->exceptionOf($response);

        if ($exception !== null) {
            // The pipeline already reported it while turning it into a response.
            return $this->error($request, $exception, report: false);
        }

        $recorded = $request->attributes->get(self::ATTRIBUTE);

        if (is_array($recorded) && is_int($recorded['status'] ?? null)) {
            $response->setStatusCode($recorded['status']);

            foreach (is_array($recorded['headers'] ?? null) ? $recorded['headers'] : [] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $response->headers->set($name, $value);
                }
            }
        }

        return $response;
    }

    private function error(Request $request, Throwable $throwable, bool $report): JsonResponse
    {
        $error = ProtocolErrorException::fromThrowable($throwable);

        if ($report && $error->status >= 500) {
            $this->handler->report($throwable);
        }

        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $this->requestId($request),
            'error' => ['code' => $error->rpcCode, 'message' => $error->content(), 'data' => self::data($error)],
        ], $error->status, $error->responseHeaders());
    }

    /**
     * The JSON-RPC id of the request, or null when it has none.
     */
    private function requestId(Request $request): int|string|null
    {
        $body = json_decode((string) $request->getContent(), true);
        $id = is_array($body) ? ($body['id'] ?? null) : null;

        return is_int($id) || is_string($id) ? $id : null;
    }

    private function exceptionOf(SymfonyResponse $response): ?Throwable
    {
        if ($response instanceof JsonResponse || $response instanceof Response || $response instanceof RedirectResponse) {
            return $response->exception;
        }

        return null;
    }
}
