<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support\StructuredFields;

/**
 * An RFC 8941 Token (`foo123/456`), kept apart from a String (`"foo"`).
 */
final readonly class Token
{
    public function __construct(public string $value) {}
}
