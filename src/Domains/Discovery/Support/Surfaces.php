<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery\Support;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Location\Contracts\LocationSource;

/**
 * Which of Barker's surfaces are switched on, as the profile advertises
 * them. It reads config on every call, so a long-running worker sees the
 * same values a fresh request would.
 */
final readonly class Surfaces
{
    public function __construct(
        private Repository $config,
        private LocationSource $locations,
    ) {}

    /**
     * The REST binding (`routes.enabled`).
     */
    public function rest(): bool
    {
        return $this->flag('barker.routes.enabled');
    }

    /**
     * The MCP web server (`mcp.web.enabled`).
     */
    public function mcp(): bool
    {
        return $this->flag('barker.mcp.web.enabled');
    }

    /**
     * Catalog search, lookup and product (`catalog.enabled`).
     */
    public function catalog(): bool
    {
        return $this->flag('barker.catalog.enabled');
    }

    /**
     * Location search and lookup: `locations.enabled`, and at least one
     * location in the bound `LocationSource`. A source that throws is
     * reported and counts as empty, so discovery never breaks.
     */
    public function locations(): bool
    {
        return $this->flag('barker.locations.enabled')
            && rescue(fn (): bool => $this->locations->all() !== [], false);
    }

    /**
     * The identity-linking capability (`identity_linking.enabled`).
     */
    public function identityLinking(): bool
    {
        return $this->flag('barker.identity_linking.enabled');
    }

    private function flag(string $key): bool
    {
        $value = $this->config->get($key, true);

        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) ? (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true) : true;
    }
}
