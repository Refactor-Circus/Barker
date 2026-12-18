<?php

declare(strict_types=1);

namespace Workbench\App\Conformance;

use DateTimeImmutable;
use Illuminate\Support\Facades\Http;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Throwable;

/**
 * Fetches the conformance suite's agent profiles from its local mock
 * server. Barker accepts only https profile URLs on public addresses, so
 * the suite is given `https://{agentHost}/profiles/...` and this fetcher
 * reads the same path from `{agentOrigin}` (the suite's mock agent,
 * `http://127.0.0.1:8285` by default). Any other profile URL is refused as
 * unreachable: the conformance workbench talks to nothing else.
 */
final readonly class ConformanceProfileFetcher implements ProfileFetcher
{
    public function __construct(
        private string $agentHost,
        private string $agentOrigin,
    ) {}

    public function fetch(string $uri): PlatformProfile
    {
        if (strtolower((string) parse_url($uri, PHP_URL_HOST)) !== strtolower($this->agentHost)) {
            throw ProtocolErrorException::profileUnreachable();
        }

        try {
            $response = Http::timeout(5)->get(rtrim($this->agentOrigin, '/').(string) parse_url($uri, PHP_URL_PATH));
        } catch (Throwable $exception) {
            throw ProtocolErrorException::profileUnreachable(previous: $exception);
        }

        if (! $response->successful()) {
            throw ProtocolErrorException::profileUnreachable();
        }

        $ucp = $response->json('ucp');

        if (! is_array($ucp) || ! is_string($ucp['version'] ?? null) || ! is_array($ucp['capabilities'] ?? null)) {
            throw ProtocolErrorException::profileMalformed();
        }

        $keys = $response->json('keys');

        /** @var array<string, list<array<string, mixed>>> $capabilities */
        $capabilities = $ucp['capabilities'];

        /** @var list<array<string, mixed>> $keys */
        $keys = is_array($keys) ? array_values($keys) : [];

        return new PlatformProfile($uri, $ucp['version'], $capabilities, $keys, 0, new DateTimeImmutable);
    }
}
