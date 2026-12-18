<?php

declare(strict_types=1);

use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use RefactorCircus\Barker\Mcp\Adapter\BarkerServer;
use RefactorCircus\Barker\Mcp\Adapter\UcpHttpTransport;

/*
 * Canaries: exactly the laravel/mcp behaviour Barker's MCP adapter relies
 * on, its public contracts only. A laravel/mcp release that changes one of
 * these fails here first, by name; the wire-level tests (Feature/Mcp,
 * Conformance) stay the safety net for everything the adapter builds on
 * top.
 */

/**
 * A transport that records what a server sends.
 */
final class CanaryTransport implements Transport
{
    /** @var list<string> */
    public array $sent = [];

    /** @var (Closure(string): void)|null */
    public ?Closure $handler = null;

    public function onReceive(Closure $handler): void
    {
        $this->handler = $handler;
    }

    public function run(): mixed
    {
        return null;
    }

    public function send(string $message): void
    {
        $this->sent[] = $message;
    }

    public function stream(Closure $stream): void
    {
        $stream();
    }

    /**
     * @return array<string, mixed>
     */
    public function receive(string $message): array
    {
        $this->sent = [];
        ($this->handler)($message);

        return $this->sent === [] ? [] : json_decode($this->sent[0], true);
    }
}

final class CanaryMethod implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, ['canary' => true]);
    }
}

final class CanaryRefusingMethod implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        throw new JsonRpcException('Refused.', -32001, $request->id, ['code' => 'profile_unreachable']);
    }
}

final class CanaryRefusingServer extends Server
{
    protected function boot(): void
    {
        $this->addMethod('tools/call', CanaryRefusingMethod::class);
    }
}

final class CanaryServer extends Server
{
    protected function boot(): void
    {
        $this->addMethod('tools/list', CanaryMethod::class);
    }
}

/**
 * Start a server on a recording transport.
 *
 * @param  class-string<Server>  $server
 */
function canaryStart(string $server): CanaryTransport
{
    $transport = new CanaryTransport;
    (new $server($transport))->start();

    return $transport;
}

/**
 * The parameter types and return type of an interface method, as strings.
 *
 * @param  class-string  $interface
 * @return array{parameters: list<string>, return: string}
 */
function canarySignature(string $interface, string $method): array
{
    $reflection = new ReflectionMethod($interface, $method);

    return [
        'parameters' => array_map(fn (ReflectionParameter $parameter): string => (string) $parameter->getType(), $reflection->getParameters()),
        'return' => (string) ($reflection->getReturnType() ?? 'mixed'),
    ];
}

it('lets addMethod() replace a built-in method', function () {
    $answer = canaryStart(CanaryServer::class)->receive('{"jsonrpc":"2.0","id":7,"method":"tools/list"}');

    expect($answer)->toBe(['jsonrpc' => '2.0', 'id' => 7, 'result' => ['canary' => true]]);
});

it('keeps the Transport contract UcpHttpTransport implements', function () {
    expect(is_subclass_of(UcpHttpTransport::class, Transport::class))->toBeTrue()
        ->and(array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(Transport::class))->getMethods()))
        ->toEqualCanonicalizing(['onReceive', 'run', 'send', 'stream'])
        ->and(canarySignature(Transport::class, 'onReceive'))->toBe(['parameters' => ['Closure'], 'return' => 'void'])
        ->and(canarySignature(Transport::class, 'send'))->toBe(['parameters' => ['string'], 'return' => 'void'])
        ->and(canarySignature(Transport::class, 'stream'))->toBe(['parameters' => ['Closure'], 'return' => 'void'])
        ->and(canarySignature(Transport::class, 'run'))->toBe(['parameters' => [], 'return' => 'mixed']);
});

it('keeps the Method contract and the server constructor', function () {
    expect(canarySignature(Method::class, 'handle'))->toBe([
        'parameters' => [JsonRpcRequest::class, ServerContext::class],
        'return' => 'Traversable|'.JsonRpcResponse::class.'|array',
    ])->and(canarySignature(Server::class, 'addMethod'))->toBe(['parameters' => ['string', 'string'], 'return' => 'void'])
        ->and(canarySignature(Server::class, '__construct'))->toBe(['parameters' => [Transport::class], 'return' => 'mixed']);
});

it('serialises a JsonRpcException with its id, code, message and data', function () {
    $exception = new JsonRpcException('Too many requests.', -32000, 'req-1', ['code' => 'rate_limited', 'retry_after' => 30]);

    expect($exception->toJsonRpcResponse()->toArray())->toBe([
        'jsonrpc' => '2.0',
        'id' => 'req-1',
        'error' => ['code' => -32000, 'message' => 'Too many requests.', 'data' => ['code' => 'rate_limited', 'retry_after' => 30]],
    ]);
});

it('sends a method\'s JsonRpcException as the error reply', function () {
    $answer = canaryStart(CanaryRefusingServer::class)->receive('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"x"}}');

    expect($answer)->toBe([
        'jsonrpc' => '2.0',
        'id' => 3,
        'error' => ['code' => -32001, 'message' => 'Refused.', 'data' => ['code' => 'profile_unreachable']],
    ]);
});

it('answers initialize and server/discover with Barker\'s name, version and instructions', function () {
    $transport = canaryStart(BarkerServer::class);

    $initialize = $transport->receive('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}');
    $discover = $transport->receive('{"jsonrpc":"2.0","id":2,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}');

    expect($initialize['result']['serverInfo'])->toMatchArray(['name' => 'Barker', 'version' => '0.1.0'])
        ->and($initialize['result']['instructions'])->toBe(__('barker::mcp.instructions'))
        ->and($initialize['result']['capabilities'])->toHaveKey('tools')
        ->and($discover['result']['instructions'])->toBe(__('barker::mcp.instructions'))
        ->and($discover['result']['capabilities'])->toHaveKey('tools')
        ->and($discover['result']['_meta']['io.modelcontextprotocol/serverInfo'])->toMatchArray(['name' => 'Barker']);
});

it('sends nothing for a notification', function () {
    expect(canaryStart(BarkerServer::class)->receive('{"jsonrpc":"2.0","method":"notifications/initialized"}'))->toBe([]);
});
