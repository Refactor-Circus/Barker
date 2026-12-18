<?php

declare(strict_types=1);

namespace RefactorCircus\Barker;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\URL;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;

/**
 * Barker's public helpers for a host application.
 *
 * It reads config on every call, so a long-running worker sees the same
 * values a fresh request would.
 */
final class Barker
{
    /**
     * The protected resource (RFC 9728) of the REST endpoint.
     */
    public const string REST_RESOURCE = 'barker-rest';

    /**
     * The protected resource (RFC 9728) of the MCP endpoint.
     */
    public const string MCP_RESOURCE = 'barker-mcp';

    public function __construct(private readonly Repository $config) {}

    /**
     * The reverse-domain namespace of Barker's vendor extensions
     * (`extensions.namespace`), derived from `app.url`'s host when unset:
     * `https://shop.example.com` gives `com.example.shop`. Empty when
     * neither gives one.
     */
    public function extensionNamespace(): string
    {
        $namespace = $this->config->get('barker.extensions.namespace');

        if (is_string($namespace) && $namespace !== '') {
            return $namespace;
        }

        $url = $this->config->get('app.url');
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        if (! is_string($host) || $host === '') {
            return '';
        }

        return implode('.', array_reverse(explode('.', strtolower($host))));
    }

    /**
     * The paths a host's CORS config should open to browser-based agents:
     * the profile, the REST operations and the MCP endpoint.
     *
     * @return list<string>
     */
    public function corsPaths(): array
    {
        $prefix = trim($this->string('barker.routes.prefix', 'ucp'), '/');
        $base = $prefix === '' ? '' : $prefix.'/';

        return [
            '.well-known/ucp',
            $base.'catalog/*',
            $base.'locations/*',
            trim($this->string('barker.mcp.web.route', 'ucp/mcp'), '/'),
        ];
    }

    /**
     * The OAuth scopes Barker serves, scope => translated description: what
     * a host without Guardian registers with its own authorization server.
     *
     * @return array<string, string>
     */
    public function scopes(): array
    {
        $scopes = [];

        foreach (UcpScope::cases() as $scope) {
            $scopes[$scope->value] = $scope->description();
        }

        return $scopes;
    }

    /**
     * Barker's protected resources (RFC 9728), keyed `barker-rest` and
     * `barker-mcp`: the path (`uri`) and absolute identifier (`resource`,
     * the token audience), the name, `scopes_supported`, the request paths
     * each covers, and where its metadata document belongs. Guardian serves
     * them while `guardian.enabled` is on; a host without Guardian serves
     * them itself.
     *
     * @return array<string, array{key: string, uri: string, resource: string, name: string, scopes_supported: list<string>, covers: list<string>, metadata_url: string}>
     */
    public function protectedResources(): array
    {
        $paths = [
            self::REST_RESOURCE => trim($this->string('barker.routes.prefix', 'ucp'), '/'),
            self::MCP_RESOURCE => trim($this->string('barker.mcp.web.route', 'ucp/mcp'), '/'),
        ];
        $resources = [];

        foreach ($paths as $key => $path) {
            $name = __('barker::identity.resources.'.$key);

            $resources[$key] = [
                'key' => $key,
                'uri' => '/'.$path,
                'resource' => rtrim(URL::to('/'.$path), '/'),
                'name' => is_string($name) ? $name : $key,
                'scopes_supported' => UcpScope::values(),
                'covers' => [$path],
                'metadata_url' => URL::to('/.well-known/oauth-protected-resource'.($path === '' ? '' : '/'.$path)),
            ];
        }

        return $resources;
    }

    private function string(string $key, string $default): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value) ? $value : $default;
    }
}
