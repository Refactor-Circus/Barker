<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;

/**
 * Checks `config/barker.php` at boot and throws
 * `InvalidConfigurationException`, naming the key, for any setting Barker
 * cannot serve a conformant, safe surface with.
 */
final class ConfigValidator
{
    /**
     * A reverse-domain name, as UCP's `reverse_domain_name.json` defines it.
     */
    public const string REVERSE_DOMAIN = '/^[a-z](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9_-]*[a-z0-9_])?)+$/';

    /**
     * Settings each integration needs before its flag may be on.
     *
     * @var array<string, list<string>>
     */
    private const array INTEGRATION_SETTINGS = [
        'showroom' => ['attributes.title', 'attributes.price'],
        'polycart' => ['cart_type'],
        'roster' => ['source'],
    ];

    public function __construct(
        private readonly Repository $config,
        private readonly Barker $barker,
        private readonly bool $production,
    ) {}

    public function validate(): void
    {
        $this->validateDiscovery();
        $this->validateSigningKeys();
        $this->validateNamespace();
        $this->validateEndpoints();
        $this->validateIdentityLinking();
        $this->validateIntegrations();
    }

    private function validateDiscovery(): void
    {
        $maxAge = $this->config->get('barker.discovery.max_age', 300);

        if (! is_numeric($maxAge) || (int) $maxAge < 60) {
            throw InvalidConfigurationException::forKey('barker.discovery.max_age', 'UCP requires a profile max-age of at least 60 seconds.');
        }
    }

    private function validateSigningKeys(): void
    {
        $keys = $this->config->get('barker.signing.keys', []);
        $active = 0;

        foreach (is_array($keys) ? $keys : [] as $key) {
            if (is_array($key) && ($key['status'] ?? null) === 'active') {
                $active++;
            }
        }

        if ($active > 1) {
            throw InvalidConfigurationException::forKey('barker.signing.keys', 'at most one signing key may be active; mark the others retiring.');
        }
    }

    private function validateNamespace(): void
    {
        if (! $this->flag('barker.catalog.enabled', true)) {
            return;
        }

        if (preg_match(self::REVERSE_DOMAIN, $this->barker->extensionNamespace()) !== 1) {
            throw InvalidConfigurationException::forKey('barker.extensions.namespace', 'set a reverse-domain namespace such as com.example, or an app.url with a domain host.');
        }
    }

    private function validateEndpoints(): void
    {
        if (! $this->production) {
            return;
        }

        if ($this->flag('barker.routes.enabled', true) && ! $this->isHttps($this->string('barker.routes.prefix', 'ucp'))) {
            throw InvalidConfigurationException::forKey('barker.routes.prefix', 'the REST endpoint must be https in production; set app.url to an https URL.');
        }

        if ($this->flag('barker.mcp.web.enabled', true) && ! $this->isHttps($this->string('barker.mcp.web.route', 'ucp/mcp'))) {
            throw InvalidConfigurationException::forKey('barker.mcp.web.route', 'the MCP endpoint must be https in production; set app.url to an https URL.');
        }
    }

    private function validateIdentityLinking(): void
    {
        $scopes = $this->config->get('barker.identity_linking.scopes', []);

        if (! is_array($scopes)) {
            throw InvalidConfigurationException::forKey('barker.identity_linking.scopes', 'map each scope to its policy object, e.g. [\''.UcpScope::CatalogSearch->value.'\' => []].');
        }

        $served = array_map(fn (UcpScope $scope): string => $scope->value, UcpScope::cases());

        foreach (array_keys($scopes) as $scope) {
            if (! in_array($scope, $served, true)) {
                throw InvalidConfigurationException::forKey('barker.identity_linking.scopes', sprintf('[%s] is not a scope Barker serves (%s).', $scope, implode(', ', $served)));
            }
        }
    }

    private function validateIntegrations(): void
    {
        foreach (self::INTEGRATION_SETTINGS as $integration => $settings) {
            if (! $this->flag("barker.{$integration}.enabled", false)) {
                continue;
            }

            foreach ($settings as $setting) {
                $value = $this->config->get("barker.{$integration}.{$setting}");

                if (! is_string($value) || trim($value) === '') {
                    throw InvalidConfigurationException::forKey("barker.{$integration}.{$setting}", sprintf('the %s integration is enabled but this setting is empty.', $integration));
                }
            }
        }
    }

    /**
     * Whether the endpoint at the path is https, as the profile will
     * advertise it from `app.url` (an absolute path is taken as is).
     */
    private function isHttps(string $path): bool
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) !== 1) {
            $path = rtrim($this->string('app.url', ''), '/').'/'.ltrim($path, '/');
        }

        return strtolower((string) parse_url($path, PHP_URL_SCHEME)) === 'https';
    }

    private function flag(string $key, bool $default): bool
    {
        $value = $this->config->get($key);

        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) ? (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default) : $default;
    }

    private function string(string $key, string $default): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value) ? $value : $default;
    }
}
