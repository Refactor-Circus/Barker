<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Support;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * The `WWW-Authenticate: Bearer` challenges of UCP identity linking
 * (RFC 6750 §3, RFC 9728 §5.1), with the `realm` UCP requires:
 *
 *     Bearer realm="{issuer}", resource_metadata="{url}"
 *     Bearer realm="{issuer}", error="invalid_token", resource_metadata="{url}"
 *     Bearer realm="{issuer}", error="insufficient_scope", scope="{set}", resource_metadata="{url}"
 *
 * and the protocol errors carrying them. The realm is the authorization
 * server's issuer (Guardian's while `guardian.enabled` is on, else the
 * application URL); the metadata URL is the protected resource's.
 */
final class BearerChallenge
{
    /**
     * @param  Closure(): string  $realm
     */
    public function __construct(
        private readonly Barker $barker,
        private readonly Repository $config,
        private readonly Closure $realm,
    ) {}

    /**
     * The protected resource a request is for: `barker-mcp` on the MCP
     * route, else `barker-rest`.
     */
    public function resourceKeyFor(Request $request): string
    {
        $route = $this->config->get('barker.mcp.web.route', 'ucp/mcp');
        $route = trim(is_string($route) ? $route : 'ucp/mcp', '/');
        $path = trim($request->path(), '/');

        return $route !== '' && ($path === $route || str_starts_with($path, $route.'/'))
            ? Barker::MCP_RESOURCE
            : Barker::REST_RESOURCE;
    }

    public function realm(): string
    {
        return ($this->realm)();
    }

    /**
     * The challenge header value. `$error` is null when no token was sent.
     *
     * @param  list<string>  $scopes  the full scope set the operation needs
     */
    public function header(string $resourceKey, ?string $error = null, array $scopes = []): string
    {
        $parameters = array_filter([
            'realm' => $this->realm(),
            'error' => $error,
            'scope' => $scopes === [] ? null : implode(' ', $scopes),
            'resource_metadata' => $this->barker->protectedResources()[$resourceKey]['metadata_url'] ?? null,
        ], fn (?string $value): bool => $value !== null && $value !== '');

        return 'Bearer '.implode(', ', array_map(
            fn (string $name, string $value): string => $name.'="'.addcslashes($value, '"\\').'"',
            array_keys($parameters),
            $parameters,
        ));
    }

    /**
     * 401 `identity_required` for a token that was sent and refused.
     */
    public function invalidToken(string $resourceKey): ProtocolErrorException
    {
        return ProtocolErrorException::identityRequired(
            ['WWW-Authenticate' => $this->header($resourceKey, 'invalid_token')],
            $this->text('invalid_token'),
        );
    }

    /**
     * 401 `identity_required` for an operation that needs a buyer's token:
     * the challenge carries `error="invalid_token"` only when a token was
     * sent (one without a user, or refused).
     */
    public function identityRequired(string $resourceKey, bool $tokenPresented): ProtocolErrorException
    {
        return ProtocolErrorException::identityRequired(
            ['WWW-Authenticate' => $this->header($resourceKey, $tokenPresented ? 'invalid_token' : null)],
            $this->text('identity_required'),
        );
    }

    /**
     * 403 `insufficient_scope`, naming the full scope set the operation
     * needs.
     *
     * @param  list<string>  $scopes
     */
    public function insufficientScope(string $resourceKey, array $scopes): ProtocolErrorException
    {
        return ProtocolErrorException::insufficientScope(
            ['WWW-Authenticate' => $this->header($resourceKey, 'insufficient_scope', $scopes)],
            $this->text('insufficient_scope'),
        );
    }

    private function text(string $key): ?string
    {
        $text = __('barker::identity.'.$key);

        return is_string($text) && $text !== 'barker::identity.'.$key ? $text : null;
    }
}
