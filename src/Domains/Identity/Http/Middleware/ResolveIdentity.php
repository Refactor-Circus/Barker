<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Identity\Contracts\IdentityResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `barker.identity`: the protocol surface is public, so a request without
 * a bearer token continues as an anonymous one. A bearer token is
 * validated by the `IdentityResolver`; a refused one answers 401
 * `identity_required` with an `invalid_token` challenge, never a silent
 * downgrade to public.
 *
 * The accepted `Identity` is the request attribute `barker.identity` and
 * the container's scoped `barker.identity` instance (read both with
 * `ResolveIdentity::identity()`). Gating an operation behind a scope is
 * `ScopePolicy::gate()`'s job, per operation.
 */
final class ResolveIdentity
{
    /**
     * The request attribute, and scoped container key, holding the
     * accepted `Identity`.
     */
    public const string ATTRIBUTE = 'barker.identity';

    public function __construct(
        private readonly IdentityResolver $resolver,
        private readonly Container $container,
    ) {}

    /**
     * @throws ProtocolErrorException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if ($bearer !== null && $bearer !== '') {
            $identity = $this->resolver->resolve($request, $bearer);

            $request->attributes->set(self::ATTRIBUTE, $identity);
            $this->container->instance(self::ATTRIBUTE, $identity);
        }

        $response = $next($request);

        if (! $response instanceof Response) {
            throw ProtocolErrorException::internal();
        }

        return $response;
    }

    /**
     * The identity `barker.identity` accepted for the request, if any.
     */
    public static function identity(Request $request): ?Identity
    {
        $identity = $request->attributes->get(self::ATTRIBUTE);

        return $identity instanceof Identity ? $identity : null;
    }

    /**
     * Whether the request sent a bearer token at all.
     */
    public static function tokenPresented(Request $request): bool
    {
        $bearer = $request->bearerToken();

        return $bearer !== null && $bearer !== '';
    }
}
