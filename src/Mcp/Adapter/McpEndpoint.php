<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Adapter;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Mcp\McpExchange;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The route handler of Barker's MCP endpoint (`mcp.web.route`), which
 * Barker registers with the Laravel router itself.
 *
 * `POST` starts `BarkerServer` on a `UcpHttpTransport` for the request and
 * answers what it replies. `GET` and `DELETE` answer 405 with
 * `Allow: POST`: the endpoint offers no server-initiated stream and no
 * session (MCP Streamable HTTP).
 *
 * A request whose `Origin` is not allowed answers 403 with a JSON-RPC
 * -32600 error, against DNS rebinding: allowed are no `Origin`, a loopback
 * host, `app.url`'s origin and `mcp.web.allowed_origins` (`*` allows any).
 */
final readonly class McpEndpoint
{
    public function __construct(
        private Container $container,
        private Repository $config,
    ) {}

    public function __invoke(Request $request): SymfonyResponse
    {
        $origin = $request->headers->get('Origin');

        if (is_string($origin) && ! $this->allowsOrigin($origin)) {
            return new JsonResponse([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => ProtocolErrorException::RPC_INVALID_REQUEST, 'message' => (string) __('barker::mcp.origin_not_allowed')],
            ], 403);
        }

        // A fresh exchange for this request, shared with the methods the server resolves.
        $this->container->forgetInstance(McpExchange::class);

        $transport = $this->container->make(UcpHttpTransport::class, [
            'request' => $request,
            'exchange' => $this->container->make(McpExchange::class),
        ]);

        $server = $this->container->make(BarkerServer::class, ['transport' => $transport]);
        $server->start();

        return $transport->run();
    }

    public function methodNotAllowed(): SymfonyResponse
    {
        return new Response('', 405, ['Allow' => 'POST']);
    }

    private function allowsOrigin(string $origin): bool
    {
        $origin = self::normalize($origin);

        if ($origin === null) {
            return false;
        }

        if (in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return true;
        }

        $configured = array_values(array_filter(Arr::wrap($this->config->get('barker.mcp.web.allowed_origins', [])), is_string(...)));

        if (in_array('*', $configured, true)) {
            return true;
        }

        $appUrl = $this->config->get('app.url');
        $allowed = array_map(self::normalize(...), [is_string($appUrl) ? $appUrl : '', ...$configured]);

        return in_array($origin, $allowed, true);
    }

    /**
     * `scheme://host[:port]`, lower-cased, without a default port; null
     * for anything but an http(s) origin.
     */
    private static function normalize(string $origin): ?string
    {
        $parts = parse_url(strtolower(trim($origin)));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? null;

        if ($port === ($parts['scheme'] === 'https' ? 443 : 80)) {
            $port = null;
        }

        return $parts['scheme'].'://'.$parts['host'].($port === null ? '' : ':'.$port);
    }
}
