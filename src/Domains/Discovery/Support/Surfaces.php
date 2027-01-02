<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery\Support;

use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;
use RefactorCircus\Keystone\Packages\PackageRegistry;

/**
 * Which of Barker's surfaces are switched on, as the profile advertises
 * them. It asks the package's features on every call, so a long-running
 * worker sees the same values a fresh request would.
 */
final readonly class Surfaces
{
    public function __construct(
        private PackageRegistry $packages,
        private LocationSource $locations,
    ) {}

    /**
     * The REST binding (`routes.enabled`).
     */
    public function rest(): bool
    {
        return $this->on('api');
    }

    /**
     * The MCP web server (`mcp.web.enabled`).
     */
    public function mcp(): bool
    {
        return $this->on('mcp');
    }

    /**
     * Catalog search, lookup and product (`catalog.enabled`).
     */
    public function catalog(): bool
    {
        return $this->on('catalog');
    }

    /**
     * Location search and lookup: `locations.enabled`, and at least one
     * location in the bound `LocationSource`. A source that throws is
     * reported and counts as empty, so discovery never breaks.
     */
    public function locations(): bool
    {
        return $this->on('locations')
            && rescue(fn (): bool => $this->locations->all() !== [], false);
    }

    /**
     * The identity-linking capability (`identity_linking.enabled`).
     */
    public function identityLinking(): bool
    {
        return $this->on('identity-linking');
    }

    private function on(string $feature): bool
    {
        return $this->packages->get('barker')->active($feature);
    }
}
