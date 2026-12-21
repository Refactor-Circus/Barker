<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support\StructuredFields;

/**
 * An RFC 8941 Inner List (`("@method" "@path");created=1618884473`): Items
 * with Parameters of its own.
 */
final readonly class InnerList
{
    /**
     * @param  list<Item>  $items
     * @param  array<string, int|float|string|bool|Token|ByteSequence>  $parameters
     */
    public function __construct(
        public array $items = [],
        public array $parameters = [],
    ) {}

    public function parameter(string $key): int|float|string|bool|Token|ByteSequence|null
    {
        return $this->parameters[$key] ?? null;
    }
}
