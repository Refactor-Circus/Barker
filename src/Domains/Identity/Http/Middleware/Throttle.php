<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\Item;
use Symfony\Component\HttpFoundation\Response;

/**
 * `barker.throttle`: `limits.per_minute` requests (default 120) per
 * principal, keyed on the first of: the token's OAuth client, its user,
 * the platform profile host (the `UCP-Agent` header on REST, a JSON-RPC
 * call's `params.arguments.meta["ucp-agent"].profile` on MCP), the client
 * IP. Put it after
 * `barker.identity`, which supplies the first two.
 *
 * Every response carries the IETF fields
 *
 *     RateLimit-Policy: "barker";q={limit};w=60
 *     RateLimit: "barker";r={remaining};t={seconds to reset}
 *
 * and past the limit it throws `rate_limited` (429, `Retry-After`, the
 * envelope).
 */
final class Throttle
{
    public const string POLICY = 'barker';

    public const int WINDOW = 60;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly Repository $config,
    ) {}

    /**
     * @throws ProtocolErrorException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limit = max(1, (int) $this->config->get('barker.limits.per_minute', 120));
        $key = 'barker:throttle:'.hash('sha256', $this->principal($request));

        if ($this->limiter->tooManyAttempts($key, $limit)) {
            $retryAfter = max(1, $this->limiter->availableIn($key));

            throw ProtocolErrorException::rateLimited($retryAfter)->withHeaders($this->headers($limit, 0, $retryAfter));
        }

        $this->limiter->hit($key, self::WINDOW);

        $response = $next($request);

        if (! $response instanceof Response) {
            throw ProtocolErrorException::internal();
        }

        $response->headers->add($this->headers($limit, $this->limiter->remaining($key, $limit), max(0, $this->limiter->availableIn($key))));

        return $response;
    }

    /**
     * The bucket the request counts against.
     */
    private function principal(Request $request): string
    {
        $identity = ResolveIdentity::identity($request);

        if ($identity?->clientId !== null) {
            return 'client:'.$identity->clientId;
        }

        $userId = $identity?->user?->getAuthIdentifier();

        if (is_string($userId) || is_int($userId)) {
            return 'user:'.$userId;
        }

        $host = $this->profileHost($request);

        if ($host !== null) {
            return 'profile:'.$host;
        }

        return 'ip:'.$request->ip();
    }

    /**
     * The host of `UCP-Agent: profile="..."`, else of the JSON-RPC call's
     * `meta["ucp-agent"].profile`, read leniently: a malformed one counts
     * against the IP instead.
     */
    private function profileHost(Request $request): ?string
    {
        $header = $request->headers->get('UCP-Agent');

        if (! is_string($header) || $header === '') {
            return $this->callProfileHost($request);
        }

        try {
            $profile = StructuredFields::parseDictionary($header)['profile'] ?? null;
        } catch (InvalidStructuredFieldException) {
            return null;
        }

        if (! $profile instanceof Item || ! is_string($profile->value)) {
            return null;
        }

        return $this->host($profile->value);
    }

    /**
     * The host of an MCP `tools/call`'s `meta["ucp-agent"].profile`.
     */
    private function callProfileHost(Request $request): ?string
    {
        if (! $request->isJson()) {
            return null;
        }

        $profile = $request->json('params.arguments.meta.ucp-agent.profile');

        return is_string($profile) ? $this->host($profile) : null;
    }

    private function host(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $limit, int $remaining, int $reset): array
    {
        return [
            'RateLimit-Policy' => sprintf('"%s";q=%d;w=%d', self::POLICY, $limit, self::WINDOW),
            'RateLimit' => sprintf('"%s";r=%d;t=%d', self::POLICY, max(0, $remaining), $reset),
        ];
    }
}
