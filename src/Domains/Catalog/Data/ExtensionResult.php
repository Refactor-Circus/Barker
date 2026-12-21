<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

use RefactorCircus\Barker\Data\Message;

/**
 * What a product extension adds to one product: `metadata` keys on the
 * product and on its variants (each under the extension namespace),
 * messages and policies.
 */
final readonly class ExtensionResult
{
    /**
     * @param  array<string, mixed>  $metadata  product `metadata` keys
     * @param  array<string, array<string, mixed>>  $variantMetadata  variant id => variant `metadata` keys
     * @param  list<Message>  $messages
     * @param  list<array<string, mixed>>  $policies  `policy.json` entries
     */
    public function __construct(
        public array $metadata = [],
        public array $variantMetadata = [],
        public array $messages = [],
        public array $policies = [],
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    /**
     * Every metadata key the result writes, product and variants.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_map(strval(...), array_keys($this->metadata));

        foreach ($this->variantMetadata as $metadata) {
            foreach (array_keys($metadata) as $key) {
                $keys[] = (string) $key;
            }
        }

        return array_values(array_unique($keys));
    }
}
