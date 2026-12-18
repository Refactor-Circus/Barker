<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Contracts;

use RefactorCircus\Barker\Domains\Signing\Data\VerificationResult;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies RFC 9421 signatures against JWKs, such as the `keys` of a
 * platform profile. It reports what it found and never applies
 * `signatures.inbound` itself.
 */
interface Verifier
{
    /**
     * Verify an inbound request: its `Content-Digest` against the body, then
     * each signature under UCP's coverage rules. It passes when one
     * signature verifies; otherwise the result carries the first failure.
     *
     * @param  list<array<string, mixed>>  $jwks  the platform's keys
     * @param  string|null  $body  the raw body; the request's content by default
     * @param  bool  $required  answer `signature_missing` for an unsigned request instead of `unsigned`
     */
    public function verify(Request $request, array $jwks, ?string $body = null, bool $required = false): VerificationResult;

    /**
     * Verify a signed response, which must cover `@status`, and
     * `content-digest` and `content-type` when it has a body.
     *
     * @param  list<array<string, mixed>>  $jwks
     */
    public function verifyResponse(Response $response, array $jwks, bool $required = true): VerificationResult;
}
