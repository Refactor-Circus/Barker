<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Protocol;

/**
 * The protocol operations Barker serves, by their `operationId` (which is
 * also the MCP tool name), with the capability each needs, the OAuth scope
 * that gates or personalises it, and the service it belongs to.
 */
enum Operation: string
{
    case SearchCatalog = 'search_catalog';
    case LookupCatalog = 'lookup_catalog';
    case GetProduct = 'get_product';
    case SearchLocations = 'search_locations';
    case LookupLocations = 'lookup_locations';

    public const string CATALOG_SEARCH = 'dev.ucp.shopping.catalog.search';

    public const string CATALOG_LOOKUP = 'dev.ucp.shopping.catalog.lookup';

    public const string LOCATION_SEARCH = 'dev.ucp.common.location.search';

    public const string LOCATION_LOOKUP = 'dev.ucp.common.location.lookup';

    /**
     * The capability the operation needs from negotiation.
     */
    public function capability(): string
    {
        return match ($this) {
            self::SearchCatalog => self::CATALOG_SEARCH,
            self::LookupCatalog, self::GetProduct => self::CATALOG_LOOKUP,
            self::SearchLocations => self::LOCATION_SEARCH,
            self::LookupLocations => self::LOCATION_LOOKUP,
        };
    }

    /**
     * The OAuth scope of the operation; locations have none.
     */
    public function scope(): ?UcpScope
    {
        return match ($this) {
            self::SearchCatalog => UcpScope::CatalogSearch,
            self::LookupCatalog, self::GetProduct => UcpScope::CatalogLookup,
            self::SearchLocations, self::LookupLocations => null,
        };
    }

    /**
     * The service the operation is served under (`dev.ucp.shopping` or
     * `dev.ucp.common`).
     */
    public function service(): string
    {
        return $this->isCatalog() ? Protocol::SHOPPING_SERVICE : Protocol::COMMON_SERVICE;
    }

    public function isCatalog(): bool
    {
        return in_array($this, [self::SearchCatalog, self::LookupCatalog, self::GetProduct], true);
    }
}
