<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Exceptions;

use RefactorCircus\Barker\Exceptions\BarkerException;

/**
 * A signature base cannot be built: a covered component is absent from the
 * message, repeated, malformed, or uses a parameter Barker does not
 * support. A verifier treats it as an invalid signature.
 */
final class InvalidSignatureBaseException extends BarkerException
{
    public static function because(string $reason): self
    {
        return new self('Cannot build the signature base: '.$reason);
    }
}
