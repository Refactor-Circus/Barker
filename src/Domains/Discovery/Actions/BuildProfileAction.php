<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery\Actions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\UrlGenerator;
use RefactorCircus\Barker\Domains\Agent\Support\BusinessCapabilities;
use RefactorCircus\Barker\Domains\Discovery\Events\ProfileBuildingActionEvent;
use RefactorCircus\Barker\Domains\Discovery\Events\ProfileBuildingFailedActionEvent;
use RefactorCircus\Barker\Domains\Discovery\Events\ProfileBuiltActionEvent;
use RefactorCircus\Barker\Domains\Discovery\Support\Surfaces;
use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;
use RefactorCircus\Barker\Protocol;
use RefactorCircus\Keystone\Actions\Action;
use stdClass;
use Throwable;

/**
 * The business profile served at `/.well-known/ucp`
 * (`profile.json#/$defs/business_schema`): the services and capabilities
 * of the surfaces that are on, no payment handlers, and the public keys.
 *
 * Registries are objects even when empty, so they serialise to `{}`. It
 * holds no per-session data. In production every endpoint is https.
 */
final class BuildProfileAction extends Action
{
    public function __construct(
        private readonly Repository $config,
        private readonly Surfaces $surfaces,
        private readonly BusinessCapabilities $capabilities,
        private readonly KeyStore $keys,
        private readonly UrlGenerator $url,
        private readonly Application $app,
    ) {}

    /**
     * @return array{ucp: array{version: string, services: object, capabilities: object, payment_handlers: object}, keys: list<array<string, string>>}
     *
     * @throws InvalidSigningKeyException when more than one key is active
     */
    protected function handle(): array
    {
        ProfileBuildingActionEvent::dispatch();

        try {
            $response = $this->build();
        } catch (Throwable $exception) {
            ProfileBuildingFailedActionEvent::dispatch($exception);

            throw $exception;
        }

        ProfileBuiltActionEvent::dispatch();

        return $response;
    }

    /**
     * @return array{ucp: array{version: string, services: object, capabilities: object, payment_handlers: object}, keys: list<array<string, string>>}
     *
     * @throws InvalidSigningKeyException when more than one key is active
     */
    private function build(): array
    {
        return [
            'ucp' => [
                'version' => Protocol::VERSION,
                'services' => (object) $this->services(),
                'capabilities' => (object) $this->capabilities(),
                'payment_handlers' => new stdClass,
            ],
            'keys' => array_map(fn (SigningKey $key): array => $key->publicJwk(), $this->keys->published()),
        ];
    }

    /**
     * One entry per enabled transport, for the shopping service and, while
     * locations are served, the common service.
     *
     * @return array<string, list<array{version: string, spec: string, transport: string, schema: string, endpoint: string}>>
     */
    private function services(): array
    {
        $services = [];
        $shopping = $this->transports('shopping');

        if ($shopping !== []) {
            $services[Protocol::SHOPPING_SERVICE] = $shopping;
        }

        $common = $this->surfaces->locations() ? $this->transports('common') : [];

        if ($common !== []) {
            $services[Protocol::COMMON_SERVICE] = $common;
        }

        return $services;
    }

    /**
     * @return list<array{version: string, spec: string, transport: string, schema: string, endpoint: string}>
     */
    private function transports(string $service): array
    {
        $entries = [];

        if ($this->surfaces->rest()) {
            $entries[] = $this->service('rest', Protocol::serviceSchemaUrl($service, 'rest.openapi.json'), $this->string('barker.routes.prefix', 'ucp'));
        }

        if ($this->surfaces->mcp()) {
            $entries[] = $this->service('mcp', Protocol::serviceSchemaUrl($service, 'mcp.openrpc.json'), $this->string('barker.mcp.web.route', 'ucp/mcp'));
        }

        return $entries;
    }

    /**
     * @return array{version: string, spec: string, transport: string, schema: string, endpoint: string}
     */
    private function service(string $transport, string $schema, string $path): array
    {
        return [
            'version' => Protocol::VERSION,
            'spec' => Protocol::specUrl('overview'),
            'transport' => $transport,
            'schema' => $schema,
            'endpoint' => $this->endpoint($path),
        ];
    }

    /**
     * The absolute URL of the path (an absolute URL is kept as is),
     * without a trailing slash; https in production.
     */
    private function endpoint(string $path): string
    {
        if (! $this->url->isValidUrl($path)) {
            $path = '/'.trim($path, '/');
        }

        $secure = $this->app->environment('production') ? true : null;

        return rtrim($this->url->to($path, [], $secure), '/');
    }

    /**
     * @return array<string, list<array{version: string, spec: string, schema: string, extends?: string|list<string>, config?: object}>>
     */
    private function capabilities(): array
    {
        $capabilities = [];

        foreach ($this->capabilities->all() as $name => $entries) {
            $capabilities[$name] = array_map(
                fn (array $entry): array => $name === BusinessCapabilities::IDENTITY_LINKING
                    ? [...$entry, 'config' => $this->identityLinkingConfig()]
                    : $entry,
                $entries,
            );
        }

        return $capabilities;
    }

    /**
     * `{scopes}` from `identity_linking.scopes` (scope => policy object,
     * `{}` when there are none), plus `providers` when configured.
     */
    private function identityLinkingConfig(): object
    {
        $scopes = $this->config->get('barker.identity_linking.scopes', []);
        $policies = [];

        foreach (is_array($scopes) ? $scopes : [] as $scope => $policy) {
            if (is_string($scope)) {
                $policies[$scope] = (object) (is_array($policy) ? $policy : []);
            }
        }

        $config = ['scopes' => (object) $policies];
        $providers = $this->config->get('barker.identity_linking.providers', []);

        if (is_array($providers) && $providers !== []) {
            $config['providers'] = (object) $providers;
        }

        return (object) $config;
    }

    private function string(string $key, string $default): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value) ? $value : $default;
    }
}
