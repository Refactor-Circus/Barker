<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support\StructuredFields;

/**
 * An RFC 8941 Byte Sequence (`:cHJldGVuZA==:`), holding the decoded bytes.
 */
final readonly class ByteSequence
{
    public function __construct(public string $bytes) {}
}
