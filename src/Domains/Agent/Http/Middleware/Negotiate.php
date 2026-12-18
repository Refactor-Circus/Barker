<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RefactorCircus\Barker\Domains\Agent\Data\AgentHeader;
use RefactorCircus\Barker\Domains\Agent\Support\Negotiator;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `barker.negotiate:{operation}`: UCP negotiation on a REST route. The
 * operation is the middleware parameter (`barker.negotiate:search_catalog`)
 * or the route default `barker.operation`.
 *
 * It reads `UCP-Agent`, then runs the `Negotiator` (platform, version,
 * digest and signatures, identity binding). An operation whose capability
 * did not survive answers HTTP 200 `capabilities_incompatible` here; any
 * other refusal is thrown for `barker.http` to render.
 *
 * Every request it sees writes one `barker.request` log line:
 * `{request_id, profile_host, operation, outcome}` with the response
 * status as the outcome. Never the body, query text or coordinates.
 */
final class Negotiate
{
    /**
     * The route default naming the operation when the middleware has no
     * parameter.
     */
    public const string OPERATION = 'barker.operation';

    public function __construct(private readonly Negotiator $negotiator) {}

    /**
     * @throws ProtocolErrorException
     */
    public function handle(Request $request, Closure $next, ?string $operation = null): Response
    {
        $operation = $this->operation($request, $operation);
        $header = $request->headers->get(AgentHeader::HEADER);
        $profileUri = null;
        $status = 500;

        try {
            $profileUri = $header === null ? null : AgentHeader::parse($header);
            $negotiated = $this->negotiator->negotiate($request, $profileUri, $operation);

            if (! $negotiated->compatible()) {
                $response = new JsonResponse($negotiated->incompatibleBody(), 200);
            } else {
                $response = $next($request);

                if (! $response instanceof Response) {
                    throw ProtocolErrorException::internal();
                }
            }

            $status = $response->getStatusCode();

            return $response;
        } catch (Throwable $exception) {
            $status = $exception instanceof ValidationException ? 400 : ProtocolErrorException::fromThrowable($exception)->status;

            throw $exception;
        } finally {
            Log::info('barker.request', [
                'request_id' => $request->headers->get('Request-Id'),
                'profile_host' => $profileUri === null ? null : AgentHeader::host($profileUri),
                'operation' => $operation->value,
                'outcome' => $status,
            ]);
        }
    }

    private function operation(Request $request, ?string $operation): Operation
    {
        if ($operation === null) {
            $route = $request->route();
            $default = $route instanceof Route ? ($route->defaults[self::OPERATION] ?? null) : null;
            $operation = is_string($default) ? $default : null;
        }

        return Operation::tryFrom((string) $operation) ?? throw ProtocolErrorException::internal();
    }
}
