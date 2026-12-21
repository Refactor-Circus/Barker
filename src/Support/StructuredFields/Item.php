<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support\StructuredFields;

/**
 * An RFC 8941 Item: a bare item with its Parameters.
 *
 * A bare item is an int (Integer), a float (Decimal), a string (String), a
 * bool (Boolean), a Token or a ByteSequence.
 */
final readonly class Item
{
    /**
     * @param  array<string, int|float|string|bool|Token|ByteSequence>  $parameters
     */
    public function __construct(
        public int|float|string|bool|Token|ByteSequence $value,
        public array $parameters = [],
    ) {}

    public function parameter(string $key): int|float|string|bool|Token|ByteSequence|null
    {
        return $this->parameters[$key] ?? null;
    }
}
