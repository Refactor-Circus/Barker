<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use RefactorCircus\Barker\Domains\Discovery\Support\Surfaces;
use RefactorCircus\Barker\Protocol;

/**
 * The capabilities this business serves, from the surfaces config turns on:
 * what negotiation intersects with a platform's, and what discovery
 * advertises.
 *
 * - `dev.ucp.shopping.catalog.{search,lookup}` while `catalog.enabled`;
 * - `dev.ucp.common.location.{search,lookup}` while `locations.enabled`;
 * - `dev.ucp.common.identity_linking` while `identity_linking.enabled`.
 *
 * Each entry is `{version, spec, schema}` (plus `extends` for an
 * extension). Discovery adds the identity-linking `config` and drops the
 * location entries when the location source is empty.
 */
final readonly class BusinessCapabilities
{
    public const string IDENTITY_LINKING = 'dev.ucp.common.identity_linking';

    public function __construct(private Surfaces $surfaces) {}

    /**
     * @return array<string, list<array{version: string, spec: string, schema: string, extends?: string|list<string>}>>
     */
    public function all(): array
    {
        $capabilities = [];

        if ($this->catalogEnabled()) {
            $capabilities[Operation::CATALOG_SEARCH] = [self::entry('shopping/catalog/search', 'shopping/catalog_search.json')];
            $capabilities[Operation::CATALOG_LOOKUP] = [self::entry('shopping/catalog/lookup', 'shopping/catalog_lookup.json')];
        }

        if ($this->locationsEnabled()) {
            $capabilities[Operation::LOCATION_SEARCH] = [self::entry('common/location/search', 'common/location_search.json')];
            $capabilities[Operation::LOCATION_LOOKUP] = [self::entry('common/location/lookup', 'common/location_lookup.json')];
        }

        if ($this->surfaces->identityLinking()) {
            $capabilities[self::IDENTITY_LINKING] = [self::entry('common/identity-linking', 'common/identity_linking.json')];
        }

        return $capabilities;
    }

    /**
     * The capability names alone, as negotiation intersects them:
     * name => list of `{version, extends?}`.
     *
     * @return array<string, list<array{version: string, extends?: string|list<string>}>>
     */
    public function versions(): array
    {
        return array_map(
            fn (array $entries): array => array_map(
                fn (array $entry): array => array_intersect_key($entry, ['version' => true, 'extends' => true]),
                $entries,
            ),
            $this->all(),
        );
    }

    public function catalogEnabled(): bool
    {
        return $this->surfaces->catalog();
    }

    /**
     * On while locations are enabled and at least one location is configured.
     */
    public function locationsEnabled(): bool
    {
        return $this->surfaces->locations();
    }

    /**
     * Whether the operation's surface is on.
     */
    public function serves(Operation $operation): bool
    {
        return $operation->isCatalog() ? $this->catalogEnabled() : $this->locationsEnabled();
    }

    /**
     * @return array{version: string, spec: string, schema: string}
     */
    private static function entry(string $spec, string $schema): array
    {
        return [
            'version' => Protocol::VERSION,
            'spec' => Protocol::specUrl($spec),
            'schema' => Protocol::schemaUrl($schema),
        ];
    }
}
