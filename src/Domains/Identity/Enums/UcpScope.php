<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Enums;

/**
 * The OAuth scopes Barker serves, named as UCP's identity linking names
 * them (`{capability}:{action}`).
 */
enum UcpScope: string
{
    case CatalogSearch = 'dev.ucp.shopping.catalog.search:read';
    case CatalogLookup = 'dev.ucp.shopping.catalog.lookup:read';

    /**
     * Every scope value, in declaration order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $scope): string => $scope->value, self::cases());
    }

    /**
     * What the scope lets an agent do, for consent screens and metadata.
     */
    public function description(): string
    {
        $key = 'barker::identity.scopes.'.$this->name;
        $text = __($key);

        return is_string($text) && $text !== $key ? $text : $this->value;
    }
}
