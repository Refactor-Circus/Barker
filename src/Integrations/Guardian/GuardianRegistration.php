<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Integrations\Guardian;

use RefactorCircus\Barker\Barker;
use RefactorCircus\Guardian\Domains\ResourceServer\Support\ProtectedResource;
use RefactorCircus\Guardian\Facades\Guardian;
use RefactorCircus\Guardian\Support\Issuer;

/**
 * Puts Barker on Guardian's OAuth layer (AC 30): the `UcpScope`s join the
 * authorization server's scope catalog, and the REST and MCP endpoints
 * become protected resources (`barker-rest`, `barker-mcp`) with RFC 9728
 * metadata under `/.well-known/oauth-protected-resource/`.
 *
 * Call it from `boot()`: Guardian binds its registries in a `booting`
 * callback, so they do not exist yet while providers register.
 */
final class GuardianRegistration
{
    public function __construct(private readonly Barker $barker) {}

    public function register(): void
    {
        Guardian::oauthScopes($this->barker->scopes());

        foreach ($this->barker->protectedResources() as $resource) {
            Guardian::protectResource(
                ProtectedResource::make($resource['key'], $resource['uri'])
                    ->name($resource['name'])
                    ->scopes($resource['scopes_supported'])
                    ->covers(...$resource['covers']),
            );
        }
    }

    /**
     * Guardian's issuer: the `realm` of Barker's bearer challenges.
     */
    public static function issuer(): string
    {
        return Issuer::url();
    }
}
