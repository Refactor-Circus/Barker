<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Adapter\Methods;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Agent\Data\AgentHeader;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Mcp\McpExchange;
use RefactorCircus\Barker\Mcp\Support\RpcError;
use RefactorCircus\Barker\Mcp\Tools\UcpTool;
use RefactorCircus\Barker\Mcp\UcpTools;
use RefactorCircus\Barker\Support\JsonPath;
use Throwable;

/**
 * `tools/call` on Barker's server, in place of laravel/mcp's (registered
 * with `Server::addMethod()`).
 *
 * The tool is found among the listed `UcpTools` by name; an unknown or
 * unlisted name is -32602. A UCP tool runs through `UcpTool::call()`: negotiation from
 * `meta["ucp-agent"]`, the operation's Data rules, the REST action. Its
 * answer is a result carrying the REST body as `structuredContent` and as
 * `content[0].text`; business outcomes (`not_found`,
 * `capabilities_incompatible`, unpriced items) are results too.
 *
 * A protocol failure is a JSON-RPC error with the UCP code mapping
 * (-32001 discovery, -32000 trust, identity, limits and availability,
 * -32600 digest and algorithm, -32602 invalid params, -32603 internal),
 * `message` and `data.content` holding the UCP content, and
 * `data: {code, content, continue_url?, retry_after?}`. Invalid params add
 * `data.messages`, one per field with its RFC 9535 path. The operation
 * and the failure are recorded on the request's `McpExchange`, from which
 * the transport sets the HTTP status and headers (and signs).
 *
 * Each UCP call writes the `barker.request` log line REST writes:
 * `{request_id, profile_host, operation, outcome}`, the outcome being the
 * HTTP status the call answers with.
 */
final readonly class CallUcpTool implements Method
{
    public function __construct(
        private Request $request,
        private ExceptionHandler $handler,
        private UcpTools $tools,
        private McpExchange $exchange,
    ) {}

    /**
     * @throws JsonRpcException
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $name = $request->get('name');

        if (! is_string($name) || $name === '') {
            throw new JsonRpcException('Missing [name] parameter.', ProtocolErrorException::RPC_INVALID_PARAMS, $request->id);
        }

        $tool = $this->tools->find($name);

        if (! $tool instanceof UcpTool) {
            throw new JsonRpcException("Tool [{$name}] not found.", ProtocolErrorException::RPC_INVALID_PARAMS, $request->id);
        }

        $this->exchange->operation($tool->operation());

        // The server has already refused arguments that are not an object.
        $arguments = $request->params['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];

        $status = 500;

        try {
            $result = $this->result($tool->call($arguments, $this->request));
            $status = 200;

            return JsonRpcResponse::result($request->id, $result);
        } catch (ValidationException $exception) {
            $status = 400;

            throw $this->invalidParams($request, $exception);
        } catch (Throwable $throwable) {
            $error = ProtocolErrorException::fromThrowable($throwable);
            $status = $error->status;

            if ($error->status >= 500) {
                $this->handler->report($throwable);
            }

            throw $this->failure($request, $error);
        } finally {
            $this->log($request, $tool, $arguments, $status);
        }
    }

    /**
     * The tool result: the body as `structuredContent` and as JSON text.
     *
     * @param  array<string, mixed>  $body
     * @return array{content: list<array{type: string, text: string}>, structuredContent: array<string, mixed>, isError: false}
     *
     * @throws JsonException
     */
    private function result(array $body): array
    {
        $text = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'structuredContent' => $body,
            'isError' => false,
        ];
    }

    /**
     * -32602, with one `recoverable` `invalid_request` message per field.
     */
    private function invalidParams(JsonRpcRequest $request, ValidationException $exception): JsonRpcException
    {
        $messages = [];

        foreach ($exception->errors() as $field => $errors) {
            $content = is_string($errors[0] ?? null) ? $errors[0] : self::text('invalid_request', namespace: 'http');
            $messages[] = Message::error('invalid_request', $content, ProtocolErrorException::RECOVERABLE, JsonPath::fromKey((string) $field))->toArray();
        }

        $error = ProtocolErrorException::invalidRequest($messages[0]['content'] ?? null, $messages[0]['path'] ?? null);

        return $this->failure($request, $error, $messages === [] ? null : $messages);
    }

    /**
     * The JSON-RPC error answering a protocol failure, recorded on the
     * exchange for the transport.
     *
     * @param  list<array<string, string>>|null  $messages
     */
    private function failure(JsonRpcRequest $request, ProtocolErrorException $error, ?array $messages = null): JsonRpcException
    {
        $this->exchange->failure($error);

        return new JsonRpcException($error->content(), $error->rpcCode, $request->id, RpcError::data($error, $messages));
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private function log(JsonRpcRequest $request, UcpTool $tool, array $arguments, int $status): void
    {
        $meta = $arguments['meta'] ?? null;
        $agent = is_array($meta) ? ($meta['ucp-agent'] ?? null) : null;
        $profile = is_array($agent) ? ($agent['profile'] ?? null) : null;
        $requestId = $this->request->headers->get('Request-Id');

        Log::info('barker.request', [
            'request_id' => is_string($requestId) && $requestId !== '' ? $requestId : (string) $request->id,
            'profile_host' => is_string($profile) ? AgentHeader::host($profile) : null,
            'operation' => $tool->operation()->value,
            'outcome' => $status,
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = [], string $namespace = 'mcp'): string
    {
        $text = __('barker::'.$namespace.'.'.$key, $replace);

        return is_string($text) ? $text : $key;
    }
}
