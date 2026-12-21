<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Adapter;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Mcp\Server\Contracts\Transport;
use RefactorCircus\Barker\Domains\Signing\Contracts\Signer;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Mcp\McpExchange;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The UCP MCP binding over Streamable HTTP, one request at a time: a
 * laravel/mcp `Transport` that answers with the HTTP status UCP requires.
 *
 * - no reply (a notification): 202, no body;
 * - a protocol failure `CallUcpTool` recorded on the `McpExchange`: its
 *   UCP status (401, 403, 409, 422, 424, 429, 503, 500, ...) and headers
 *   (`WWW-Authenticate`, `Retry-After`);
 * - any other JSON-RPC error: 404 for -32601, 500 for -32603, else 400;
 * - a result: 200.
 *
 * It echoes `Request-Id`, and signs the response (RFC 9421 with
 * `Content-Digest`) when the operation called is listed in
 * `signatures.responses`. Barker's methods never stream: `stream()` runs
 * the stream at once and the last message is the answer.
 */
final class UcpHttpTransport implements Transport
{
    /**
     * @var (Closure(string): void)|null
     */
    private ?Closure $handler = null;

    private ?string $reply = null;

    public function __construct(
        private readonly Request $request,
        private readonly McpExchange $exchange,
        private readonly Signer $signer,
        private readonly Repository $config,
    ) {}

    public function onReceive(Closure $handler): void
    {
        $this->handler = $handler;
    }

    public function send(string $message): void
    {
        $this->reply = $message;
    }

    public function stream(Closure $stream): void
    {
        $stream();
    }

    public function run(): SymfonyResponse
    {
        if ($this->handler !== null) {
            ($this->handler)((string) $this->request->getContent());
        }

        if ($this->reply === null) {
            return $this->echoRequestId(new Response('', 202));
        }

        $failure = $this->exchange->failure;
        $headers = ['Content-Type' => 'application/json', ...($failure?->responseHeaders() ?? [])];
        $response = $this->echoRequestId(new Response($this->reply, $this->status($failure), $headers));

        return $this->signed($response);
    }

    private function status(?ProtocolErrorException $failure): int
    {
        if ($failure !== null) {
            return $failure->status;
        }

        $reply = json_decode((string) $this->reply, true);
        $error = is_array($reply) ? ($reply['error'] ?? null) : null;

        if (! is_array($error)) {
            return 200;
        }

        return match ($error['code'] ?? null) {
            -32601 => 404,
            ProtocolErrorException::RPC_INTERNAL => 500,
            default => 400,
        };
    }

    private function echoRequestId(SymfonyResponse $response): SymfonyResponse
    {
        $requestId = $this->request->headers->get('Request-Id');

        if (is_string($requestId) && $requestId !== '') {
            $response->headers->set('Request-Id', $requestId);
        }

        return $response;
    }

    private function signed(SymfonyResponse $response): SymfonyResponse
    {
        $operation = $this->exchange->operation;
        $signed = $this->config->get('barker.signatures.responses', []);

        if ($operation === null || ! is_array($signed) || ! in_array($operation->value, $signed, true)) {
            return $response;
        }

        return $this->signer->signResponse($response);
    }
}
