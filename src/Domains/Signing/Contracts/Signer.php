<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Contracts;

use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs HTTP messages (RFC 9421) with the business's active key.
 */
interface Signer
{
    /**
     * Add `Content-Digest` (with a body), `Signature-Input`
     * (`("@status" "content-digest" "content-type");created;keyid`) and
     * `Signature`. Without an active key the response is returned as it is.
     */
    public function signResponse(Response $response): Response;

    /**
     * Sign a request in place: `Content-Digest` when it has a body and none
     * is set, then `Signature-Input` and `Signature` under the next free
     * `sig{n}` label. By default the components are those UCP requires.
     *
     * @param  list<string>|null  $components  the covered component identifiers, in order
     * @param  SigningKey|null  $key  the key to sign with; the active key by default
     * @param  array<string, int|string|bool>  $parameters  signature parameters over the defaults (`created`, `keyid`), e.g. `expires` or `tag`
     *
     * @throws InvalidSigningKeyException when there is no key to sign with
     */
    public function signRequest(Request $request, ?array $components = null, ?SigningKey $key = null, array $parameters = []): Request;

    /**
     * The raw signature over a signature base.
     *
     * @throws InvalidSigningKeyException when there is no key to sign with
     */
    public function sign(string $signatureBase, ?SigningKey $key = null): string;
}
