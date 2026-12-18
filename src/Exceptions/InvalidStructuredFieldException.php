<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * An HTTP field value that is not a valid RFC 8941 Structured Field, or a
 * value that cannot be serialised as one.
 */
final class InvalidStructuredFieldException extends BarkerException
{
    /**
     * The character offset the parser stopped at, when it was parsing.
     */
    public private(set) ?int $offset = null;

    public static function at(int $offset, string $reason): self
    {
        $exception = new self(sprintf('Invalid structured field at offset %d: %s', $offset, $reason));
        $exception->offset = $offset;

        return $exception;
    }

    public static function unserialisable(string $reason): self
    {
        return new self('Cannot serialise structured field: '.$reason);
    }
}
