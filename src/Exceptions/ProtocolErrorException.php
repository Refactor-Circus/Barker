<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use RefactorCircus\Barker\Data\Envelope;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Protocol;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * A protocol failure, carrying everything both transports need to answer it:
 * the UCP error `code`, the REST status, the JSON-RPC code for MCP, the
 * message severity, and optional `Retry-After`, `continue_url`, RFC 9535
 * `path` and extra response headers (such as `WWW-Authenticate`).
 *
 * Its message is the envelope's `content`, written for the agent. REST
 * answers it as the UCP error envelope (`barker.http`, or `render()`
 * elsewhere); MCP as a JSON-RPC error whose `data` is
 * `{code, content, continue_url?, retry_after?}`.
 */
final class ProtocolErrorException extends BarkerException
{
    public const string RECOVERABLE = 'recoverable';

    public const string REQUIRES_BUYER_INPUT = 'requires_buyer_input';

    public const string REQUIRES_BUYER_REVIEW = 'requires_buyer_review';

    public const string UNRECOVERABLE = 'unrecoverable';

    /**
     * JSON-RPC: invalid request (digest and algorithm failures).
     */
    public const int RPC_INVALID_REQUEST = -32600;

    /**
     * JSON-RPC: invalid params (validation, `request_too_large`, cursors).
     */
    public const int RPC_INVALID_PARAMS = -32602;

    /**
     * JSON-RPC: internal error.
     */
    public const int RPC_INTERNAL = -32603;

    /**
     * UCP: a server error (401, 403, 409, 429, 503 and trust failures).
     */
    public const int RPC_SERVER = -32000;

    /**
     * UCP: a discovery or negotiation failure.
     */
    public const int RPC_DISCOVERY = -32001;

    /**
     * The REST status the error answers with.
     */
    public protected(set) int $status = 500;

    /**
     * @param  array<string, string>  $headers  extra response headers, e.g. `WWW-Authenticate`
     */
    public function __construct(
        public readonly string $ucpCode,
        string $content,
        int $status,
        public readonly int $rpcCode,
        public readonly string $severity = self::UNRECOVERABLE,
        public readonly ?int $retryAfter = null,
        public readonly ?string $continueUrl = null,
        public readonly ?string $path = null,
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($content, 0, $previous);

        $this->status = $status;
    }

    public static function invalidProfileUrl(?string $content = null): self
    {
        return self::make('invalid_profile_url', 400, self::RPC_DISCOVERY, $content);
    }

    public static function profileUnreachable(?string $content = null, ?Throwable $previous = null): self
    {
        return self::make('profile_unreachable', 424, self::RPC_DISCOVERY, $content, previous: $previous);
    }

    public static function profileMalformed(?string $content = null, ?Throwable $previous = null): self
    {
        return self::make('profile_malformed', 422, self::RPC_DISCOVERY, $content, previous: $previous);
    }

    public static function versionUnsupported(?string $content = null): self
    {
        return self::make('version_unsupported', 422, self::RPC_DISCOVERY, $content ?? self::text('version_unsupported', ['version' => Protocol::VERSION]));
    }

    public static function profileNotTrusted(?string $content = null): self
    {
        return self::make('profile_not_trusted', 403, self::RPC_SERVER, $content);
    }

    public static function signatureMissing(?string $content = null): self
    {
        return self::make('signature_missing', 401, self::RPC_SERVER, $content);
    }

    public static function signatureInvalid(?string $content = null): self
    {
        return self::make('signature_invalid', 401, self::RPC_SERVER, $content);
    }

    public static function keyNotFound(?string $content = null): self
    {
        return self::make('key_not_found', 401, self::RPC_SERVER, $content);
    }

    public static function digestMismatch(?string $content = null): self
    {
        return self::make('digest_mismatch', 400, self::RPC_INVALID_REQUEST, $content);
    }

    public static function algorithmUnsupported(?string $content = null): self
    {
        return self::make('algorithm_unsupported', 400, self::RPC_INVALID_REQUEST, $content);
    }

    /**
     * Input the caller can fix: 400 `invalid_request`, `recoverable`, with the
     * RFC 9535 path of the offending field when there is one.
     */
    public static function invalidRequest(?string $content = null, ?string $path = null): self
    {
        return self::make('invalid_request', 400, self::RPC_INVALID_PARAMS, $content, self::RECOVERABLE, path: $path);
    }

    /**
     * A REST body that is not JSON: 415.
     */
    public static function unsupportedMediaType(?string $content = null): self
    {
        return self::make('unsupported_media_type', 415, self::RPC_INVALID_REQUEST, $content, self::RECOVERABLE);
    }

    public static function requestTooLarge(?string $content = null, ?string $path = null): self
    {
        return self::make('request_too_large', 400, self::RPC_INVALID_PARAMS, $content, self::RECOVERABLE, path: $path);
    }

    public static function invalidCursor(?string $content = null, ?string $path = '$.pagination.cursor'): self
    {
        return self::make('invalid_cursor', 400, self::RPC_INVALID_PARAMS, $content, self::RECOVERABLE, path: $path);
    }

    public static function rateLimited(int $retryAfter, ?string $content = null): self
    {
        return self::make('rate_limited', 429, self::RPC_SERVER, $content, self::RECOVERABLE, $retryAfter);
    }

    /**
     * A dependency is down or the caller must wait: 503 with `Retry-After`,
     * e.g. `unavailable('pricing_unavailable', 30)` or
     * `unavailable('discovery_throttled', 2)`.
     */
    public static function unavailable(string $code, int $retryAfter, ?string $content = null, ?Throwable $previous = null): self
    {
        return self::make($code, 503, self::RPC_SERVER, $content ?? self::text('unavailable'), self::RECOVERABLE, $retryAfter, previous: $previous);
    }

    /**
     * 401 `identity_required`; the caller passes the `WWW-Authenticate`
     * challenge it built.
     *
     * @param  array<string, string>  $headers
     */
    public static function identityRequired(array $headers = [], ?string $content = null): self
    {
        return self::make('identity_required', 401, self::RPC_SERVER, $content, self::REQUIRES_BUYER_REVIEW, headers: $headers);
    }

    /**
     * 403 `insufficient_scope`; the caller passes the `WWW-Authenticate`
     * challenge naming the full required scope set.
     *
     * @param  array<string, string>  $headers
     */
    public static function insufficientScope(array $headers = [], ?string $content = null): self
    {
        return self::make('insufficient_scope', 403, self::RPC_SERVER, $content, self::REQUIRES_BUYER_REVIEW, headers: $headers);
    }

    /**
     * 500 `internal_error`, whose content never says what failed.
     */
    public static function internal(?Throwable $previous = null): self
    {
        return self::make('internal_error', 500, self::RPC_INTERNAL, null, previous: $previous);
    }

    /**
     * Any throwable as the protocol error it answers with. A protocol error
     * stays as it is; framework HTTP failures keep their status (a 404
     * stays `not_found`, a 429 `rate_limited`); everything else is a 500
     * `internal_error`. The content is always Barker's own text, never the
     * throwable's message.
     */
    public static function fromThrowable(Throwable $throwable): self
    {
        if ($throwable instanceof self) {
            return $throwable;
        }

        if ($throwable instanceof ModelNotFoundException) {
            return self::make('not_found', 404, self::RPC_SERVER, null, previous: $throwable);
        }

        if ($throwable instanceof AuthenticationException) {
            return self::identityRequired();
        }

        if ($throwable instanceof AuthorizationException) {
            return self::make('forbidden', $throwable->status() ?? 403, self::RPC_SERVER, null, previous: $throwable);
        }

        if (! $throwable instanceof HttpExceptionInterface) {
            return self::internal($throwable);
        }

        $status = $throwable->getStatusCode();
        /** @var array<string, string> $headers */
        $headers = array_filter($throwable->getHeaders(), is_string(...));
        $retryAfter = isset($headers['Retry-After']) && ctype_digit($headers['Retry-After']) ? (int) $headers['Retry-After'] : null;
        unset($headers['Retry-After']);

        return match (true) {
            $status === 429 => self::rateLimited($retryAfter ?? 60)->withHeaders($headers),
            $status === 503 => self::unavailable('unavailable', $retryAfter ?? 60, previous: $throwable)->withHeaders($headers),
            $status >= 500 || $status < 400 => self::internal($throwable),
            default => self::make(match ($status) {
                401 => 'identity_required',
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                413 => 'request_too_large',
                415 => 'unsupported_media_type',
                default => 'invalid_request',
            }, $status, $status === 400 || $status === 413 ? self::RPC_INVALID_PARAMS : self::RPC_SERVER, null, headers: $headers, previous: $throwable),
        };
    }

    /**
     * The same error with a `continue_url` for buyer hand-off.
     */
    public function withContinueUrl(?string $continueUrl): self
    {
        return new self($this->ucpCode, $this->getMessage(), $this->status, $this->rpcCode, $this->severity, $this->retryAfter, $continueUrl, $this->path, $this->headers, $this->getPrevious());
    }

    /**
     * The same error with the given extra response headers added.
     *
     * @param  array<string, string>  $headers
     */
    public function withHeaders(array $headers): self
    {
        return new self($this->ucpCode, $this->getMessage(), $this->status, $this->rpcCode, $this->severity, $this->retryAfter, $this->continueUrl, $this->path, [...$this->headers, ...$headers], $this->getPrevious());
    }

    /**
     * The envelope's `content`.
     */
    public function content(): string
    {
        return $this->getMessage();
    }

    /**
     * The error as one envelope message.
     */
    public function toMessage(): Message
    {
        return Message::error($this->ucpCode, $this->getMessage(), $this->severity, $this->path);
    }

    /**
     * The REST response headers: the extra headers plus `Retry-After`.
     *
     * @return array<string, string>
     */
    public function responseHeaders(): array
    {
        $headers = $this->headers;

        if ($this->retryAfter !== null) {
            $headers['Retry-After'] = (string) $this->retryAfter;
        }

        return $headers;
    }

    /**
     * MCP `error.data`: `{code, content, continue_url?, retry_after?}`.
     *
     * @return array{code: string, content: string, continue_url?: string, retry_after?: int}
     */
    public function rpcData(): array
    {
        $data = ['code' => $this->ucpCode, 'content' => $this->getMessage()];

        if ($this->continueUrl !== null) {
            $data['continue_url'] = $this->continueUrl;
        }

        if ($this->retryAfter !== null) {
            $data['retry_after'] = $this->retryAfter;
        }

        return $data;
    }

    /**
     * The UCP error envelope, wherever the exception surfaces.
     */
    public function render(): JsonResponse
    {
        return new JsonResponse(Envelope::fromException($this), $this->status, $this->responseHeaders());
    }

    /**
     * Protocol refusals are expected traffic, not faults: only a server
     * error goes to the log (`false` hands it to the default reporting).
     */
    public function report(): bool
    {
        return $this->status < 500;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private static function make(
        string $code,
        int $status,
        int $rpcCode,
        ?string $content,
        string $severity = self::UNRECOVERABLE,
        ?int $retryAfter = null,
        ?string $path = null,
        array $headers = [],
        ?Throwable $previous = null,
    ): self {
        return new self($code, $content ?? self::text($code), $status, $rpcCode, $severity, $retryAfter, null, $path, $headers, $previous);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $code, array $replace = []): string
    {
        $text = __('barker::http.'.$code, $replace);

        return is_string($text) && $text !== 'barker::http.'.$code ? $text : $code;
    }
}
