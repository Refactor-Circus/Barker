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
}
