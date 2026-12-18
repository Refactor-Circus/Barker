<?php

declare(strict_types=1);

namespace RefactorCircus\Barker;

use Illuminate\Contracts\Config\Repository;

/**
 * Barker's public helpers for a host application.
 *
 * It reads config on every call, so a long-running worker sees the same
 * values a fresh request would.
 */
final class Barker
{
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

    private function string(string $key, string $default): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value) ? $value : $default;
    }
}
