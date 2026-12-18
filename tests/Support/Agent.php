<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use RefactorCircus\Barker\Domains\Agent\Contracts\HostResolver;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Protocol;

/*
|--------------------------------------------------------------------------
| Agent helpers
|--------------------------------------------------------------------------
|
| A calling platform without the network: a fake DNS resolver and a faked
| platform profile, and the headers a negotiated REST request sends.
|
|     fakePlatform(keys: [publicJwkFor(testSigningKeyPem())]);
|     protocolPost('/ucp/catalog/search', $body, ucpHeaders());
|
*/

const AGENT_TEST_PROFILE = 'https://platform.example/.well-known/ucp';

/**
 * A public address (not a documentation range) the fake resolver answers
 * with.
 */
const AGENT_TEST_ADDRESS = '93.184.215.14';

/**
 * Bind a `HostResolver` answering from the map (host => list of IPs); an
 * unmapped host resolves to nothing. Calls merge into the same map.
 *
 * @param  array<string, list<string>>  $map
 */
function fakeHostResolver(array $map): void
{
    $current = app()->bound(HostResolver::class) ? app(HostResolver::class) : null;
    $existing = $current instanceof FakeHostResolver ? $current->map : [];

    app()->instance(HostResolver::class, new FakeHostResolver([...$existing, ...array_change_key_case($map)]));
}

/**
 * Every operation's capability at `Protocol::VERSION`, as a platform
 * profile lists them.
 *
 * @return array<string, list<array{version: string}>>
 */
function allPlatformCapabilities(string $version = Protocol::VERSION): array
{
    $capabilities = [];

    foreach (Operation::cases() as $operation) {
        $capabilities[$operation->capability()] = [['version' => $version]];
    }

    return $capabilities;
}

/**
 * A platform profile document.
 *
 * @param  array<string, mixed>|null  $capabilities  name => entries; every operation's capability by default
 * @param  list<array<string, mixed>>  $keys
 * @return array<string, mixed>
 */
function platformProfileBody(?array $capabilities = null, array $keys = [], string $version = Protocol::VERSION): array
{
    return [
        'ucp' => [
            'version' => $version,
            'services' => (object) [],
            'capabilities' => (object) ($capabilities ?? allPlatformCapabilities()),
            'payment_handlers' => (object) [],
        ],
        'keys' => $keys,
    ];
}

/**
 * Fake the platform at `$uri`: its host resolves to a public address and
 * its profile answers 200 with the given capabilities and keys. Pass the
 * JWK of a test key (`publicJwkFor(testSigningKeyPem())`) to verify
 * signed requests.
 *
 * @param  array<string, mixed>|null  $capabilities
 * @param  list<array<string, mixed>>  $keys
 * @param  array<string, string>  $headers
 */
function fakePlatform(
    ?array $capabilities = null,
    array $keys = [],
    string $uri = AGENT_TEST_PROFILE,
    string $version = Protocol::VERSION,
    array $headers = ['Cache-Control' => 'max-age=300'],
): void {
    fakeHostResolver([(string) parse_url($uri, PHP_URL_HOST) => [AGENT_TEST_ADDRESS]]);

    Http::fake([$uri => Http::response(platformProfileBody($capabilities, $keys, $version), 200, $headers)]);
}

/**
 * The `UCP-Agent` header value naming the profile.
 */
function agentHeader(string $profile = AGENT_TEST_PROFILE): string
{
    return 'profile="'.$profile.'"';
}

/**
 * The headers a negotiated REST request sends, `UCP-Agent` and
 * `Request-Id`; headers given win.
 *
 * @param  array<string, string>  $extra
 * @return array<string, string>
 */
function ucpHeaders(array $extra = []): array
{
    return [...['UCP-Agent' => agentHeader(), 'Request-Id' => 'req-test-1'], ...$extra];
}

final class FakeHostResolver implements HostResolver
{
    /**
     * @param  array<string, list<string>>  $map
     */
    public function __construct(public array $map = []) {}

    public function resolve(string $host): array
    {
        return $this->map[strtolower($host)] ?? [];
    }
}
