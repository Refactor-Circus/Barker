<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RefactorCircus\Barker\Data\Envelope;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Mcp\Support\RpcError;
use RefactorCircus\Barker\Support\JsonPath;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;
use UnexpectedValueException;

/**
 * `barker.http`: the HTTP rules of the UCP protocol surface.
 *
 * - Responses are JSON.
 * - REST requests must send `Request-Id` (while `http.require_request_id`
 *   is on), and a body must be `application/json`.
 * - Every response echoes `Request-Id`.
 * - Every failure on the route becomes the UCP error envelope: a
 *   `ProtocolErrorException` keeps its code and status, a
 *   `ValidationException` is 400 `invalid_request` with one `recoverable`
 *   message per field and its RFC 9535 path, anything else is reported and
 *   answers 500 `internal_error`. No exception message, trace or class name
 *   reaches a body.
 *
 * `barker.http:mcp` serves the MCP route: it skips the `Request-Id` and
 * content-type rules, which JSON-RPC framing replaces, and a failure of
 * the middleware inside it (`barker.identity`, `barker.throttle`) is the
 * JSON-RPC error instead of the envelope: the request's id, the UCP code
 * mapping, `data: {code, content, continue_url?, retry_after?}`, and the
 * failure's HTTP status and headers.
 */
final class ProtocolHttp
{
    public const string MCP = 'mcp';

    public function __construct(
        private readonly Repository $config,
        private readonly ExceptionHandler $handler,
    ) {}

    public function handle(Request $request, Closure $next, ?string $transport = null): SymfonyResponse
    {
        $request->headers->set('Accept', 'application/json');
        $requestId = $request->headers->get('Request-Id');

        try {
            if ($transport !== self::MCP) {
                $this->assertRestRequest($request, $requestId);
            }

            $response = $next($request);

            if (! $response instanceof SymfonyResponse) {
                throw new UnexpectedValueException('The route did not return a response.');
            }
        } catch (Throwable $throwable) {
            $response = $this->render($request, $transport, $throwable, report: true);
        }

        $exception = $this->exceptionOf($response);

        if ($exception !== null && ! $exception instanceof HttpResponseException) {
            // The pipeline already reported it while turning it into a response.
            $response = $this->render($request, $transport, $exception, report: false);
        }

        if (is_string($requestId) && $requestId !== '') {
            $response->headers->set('Request-Id', $requestId);
        }

        return $response;
    }

    private function assertRestRequest(Request $request, ?string $requestId): void
    {
        if ($this->requiresRequestId() && ($requestId === null || trim($requestId) === '')) {
            throw ProtocolErrorException::invalidRequest(
                (string) __('barker::http.request_id_required'),
                JsonPath::fromKey('headers.Request-Id'),
            );
        }

        $body = $request->getContent();

        if ($body === '') {
            return;
        }

        if (! $this->isJsonContentType($request->headers->get('Content-Type'))) {
            throw ProtocolErrorException::unsupportedMediaType();
        }

        json_decode($body);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw ProtocolErrorException::invalidRequest((string) __('barker::http.invalid_json'), '$');
        }
    }

    private function isJsonContentType(?string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', (string) $contentType, 2)[0]));

        return $mediaType === 'application/json';
    }

    private function requiresRequestId(): bool
    {
        $value = $this->config->get('barker.http.require_request_id', true);

        if (is_bool($value)) {
            return $value;
        }

        return ! is_scalar($value) || (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);
    }

    private function render(Request $request, ?string $transport, Throwable $throwable, bool $report): JsonResponse
    {
        if ($throwable instanceof ValidationException && $transport !== self::MCP) {
            return $this->renderValidation($throwable);
        }

        $error = ProtocolErrorException::fromThrowable($throwable);

        if ($report && $error->status >= 500) {
            $this->handler->report($throwable);
        }

        if ($transport === self::MCP) {
            return RpcError::response($request, $error);
        }

        return new JsonResponse(Envelope::fromException($error), $error->status, $error->responseHeaders());
    }

    private function renderValidation(ValidationException $exception): JsonResponse
    {
        $messages = [];

        foreach ($exception->errors() as $field => $errors) {
            $content = is_string($errors[0] ?? null) ? $errors[0] : (string) __('barker::http.invalid_request');
            $messages[] = Message::error('invalid_request', $content, ProtocolErrorException::RECOVERABLE, JsonPath::fromKey((string) $field));
        }

        if ($messages === []) {
            $messages[] = ProtocolErrorException::invalidRequest()->toMessage();
        }

        return new JsonResponse(Envelope::fromMessages($messages), 400);
    }

    private function exceptionOf(SymfonyResponse $response): ?Throwable
    {
        if ($response instanceof JsonResponse || $response instanceof Response || $response instanceof RedirectResponse) {
            return $response->exception;
        }

        return null;
    }
}
