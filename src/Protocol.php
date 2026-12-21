<?php

declare(strict_types=1);

namespace RefactorCircus\Barker;

/**
 * The Universal Commerce Protocol release Barker serves, and the URLs of its
 * published specification, schemas and service documents.
 *
 * This is the one place the version literal appears under `src/` and
 * `config/`: everything else reads `Protocol::VERSION`.
 */
final class Protocol
{
    /**
     * The protocol version, as `ucp.version` carries it.
     */
    public const string VERSION = '2026-08-25';

    /**
     * Where the published release lives.
     */
    public const string BASE_URL = 'https://ucp.dev';

    /**
     * The shopping service, which holds the catalog capabilities.
     */
    public const string SHOPPING_SERVICE = 'dev.ucp.shopping';

    /**
     * The common service, which holds locations and identity linking.
     */
    public const string COMMON_SERVICE = 'dev.ucp.common';

    /**
     * A page of the specification, e.g. `specUrl('shopping/catalog/search')`.
     */
    public static function specUrl(string $page = ''): string
    {
        return self::url('specification', $page);
    }

    /**
     * A JSON Schema of the release, e.g. `schemaUrl('shopping/catalog_search.json')`.
     */
    public static function schemaUrl(string $schema): string
    {
        return self::url('schemas', $schema);
    }

    /**
     * A service document of the release, e.g.
     * `serviceSchemaUrl('shopping', 'rest.openapi.json')`.
     */
    public static function serviceSchemaUrl(string $service, string $document): string
    {
        return self::url('services', trim($service, '/').'/'.ltrim($document, '/'));
    }

    private static function url(string $section, string $path): string
    {
        $path = trim($path, '/');

        return self::BASE_URL.'/'.self::VERSION.'/'.$section.($path === '' ? '' : '/'.$path);
    }
}
