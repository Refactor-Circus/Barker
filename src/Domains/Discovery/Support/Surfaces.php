<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Which of Barker's surfaces are switched on, as the profile advertises
 * them. It reads config on every call, so a long-running worker sees the
 * same values a fresh request would.
 */
final readonly class Surfaces
{
    public function __construct(private Repository $config) {}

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
     * location to serve.
     */
    public function locations(): bool
    {
        return $this->flag('barker.locations.enabled') && $this->hasLocations();
    }

    /**
     * The identity-linking capability (`identity_linking.enabled`).
     */
    public function identityLinking(): bool
    {
        return $this->flag('barker.identity_linking.enabled');
    }

    /**
     * Whether `locations.list` holds an entry with an `id` and a `name`.
     *
     * TODO(group 7): ask `LocationSource::all()` instead, so a host's own
     * source decides.
     */
    private function hasLocations(): bool
    {
        $locations = $this->config->get('barker.locations.list', []);

        if (! is_array($locations)) {
            return false;
        }

        foreach ($locations as $location) {
            if (is_array($location) && is_scalar($location['id'] ?? null) && (string) $location['id'] !== ''
                && is_string($location['name'] ?? null) && $location['name'] !== '') {
                return true;
            }
        }

        return false;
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
