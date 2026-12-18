<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Contracts;

use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * Turns the bearer token of a protocol request into an `Identity`, or
 * refuses it. Bound to `GuardianIdentityResolver` while `guardian.enabled`
 * is on, else `GuardIdentityResolver`; a host binding wins.
 */
interface IdentityResolver
{
    /**
     * @throws ProtocolErrorException 401 `identity_required` with an
     *                                `invalid_token` challenge when the token is
     *                                malformed, expired, revoked, from an
     *                                untrusted issuer or for another audience
     */
    public function resolve(Request $request, string $bearer): Identity;
}
