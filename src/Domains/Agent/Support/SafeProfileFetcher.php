<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use JsonException;
use RefactorCircus\Barker\Domains\Agent\Contracts\HostResolver;
use RefactorCircus\Barker\Domains\Agent\Contracts\ProfileFetcher;
use RefactorCircus\Barker\Domains\Agent\Data\AgentHeader;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\Ip;
use Throwable;

/**
 * Fetches platform profiles without letting a profile URL reach inside the
 * network (SSRF) or tie up a worker:
 *
 * - the URL is `https`, with a DNS hostname (no IP literal), no userinfo
 *   or fragment, at most 2,048 characters (`invalid_profile_url`);
 * - every A and AAAA address must be public (`AddressPolicy`), and the
 *   connection is pinned to the first of them (`CURLOPT_RESOLVE`), so a
 *   second lookup cannot rebind it;
 * - no redirects, no proxy, 2 s to connect and 3 s in total;
 * - the body is read in chunks up to `agent.max_profile_bytes` (at least
 *   128 KiB).
 *
 * A refused address, a 3xx or other non-2xx, a timeout or an oversize
 * body answers 424 `profile_unreachable`, with a `barker.profile_unreachable`
 * log line giving the reason. A body that is not JSON, or not a platform
 * profile's shape, answers 422 `profile_malformed`.
 */
final readonly class SafeProfileFetcher implements ProfileFetcher
{
    public const int MIN_PROFILE_BYTES = 131_072;

    public const int CHUNK_BYTES = 8192;

    public const int CONNECT_TIMEOUT = 2;

    public const int TIMEOUT = 3;

    public function __construct(
        private Factory $http,
        private HostResolver $resolver,
        private Repository $config,
    ) {}

    public function fetch(string $uri): PlatformProfile
    {
        $uri = AgentHeader::validate($uri);
        $host = AgentHeader::host($uri) ?? '';

        if (! AgentHeader::isHostname($host)) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        $port = parse_url($uri, PHP_URL_PORT);
        $port = is_int($port) ? $port : 443;
        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw $this->unreachable($host, 'unresolved');
        }

        foreach ($addresses as $address) {
            if (! AddressPolicy::isPublic($address)) {
                throw $this->unreachable($host, 'special_purpose_address');
            }
        }

        try {
            $response = $this->http
                ->withOptions(self::requestOptions($host, $port, $addresses[0]))
                ->accept('application/json')
                ->get($uri);
        } catch (Throwable $exception) {
            throw $this->unreachable($host, 'connection_failed', $exception);
        }

        if ($response->status() < 200 || $response->status() >= 300) {
            throw $this->unreachable($host, $response->status() >= 300 && $response->status() < 400 ? 'redirect' : 'status_'.$response->status());
        }

        $body = $this->readBody($response, $host);

        return $this->profile($uri, $body, (string) $response->header('Cache-Control'));
    }

    /**
     * The Guzzle options of one fetch: pinned to `$address`, no redirects,
     * no proxy, the timeouts, and a streamed body.
     *
     * @return array{allow_redirects: false, proxy: string, connect_timeout: int, timeout: int, curl: array<int, list<string>>, stream: true}
     */
    public static function requestOptions(string $host, int $port, string $address): array
    {
        $address = Ip::isIpv6($address) ? '['.$address.']' : $address;

        return [
            'allow_redirects' => false,
            'proxy' => '',
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::TIMEOUT,
            'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$address]],
            'stream' => true,
        ];
    }

    /**
     * The seconds of `max-age` in a `Cache-Control` value; 0 without one or
     * with `no-store` / `no-cache`.
     */
    public static function maxAge(string $cacheControl): int
    {
        $directives = array_map(fn (string $directive): string => strtolower(trim($directive)), explode(',', $cacheControl));

        if (in_array('no-store', $directives, true) || in_array('no-cache', $directives, true)) {
            return 0;
        }

        foreach ($directives as $directive) {
            if (preg_match('/^max-age\s*=\s*"?(\d{1,10})"?$/', $directive, $match) === 1) {
                return (int) $match[1];
            }
        }

        return 0;
    }

    private function readBody(Response $response, string $host): string
    {
        $limit = max(self::MIN_PROFILE_BYTES, (int) $this->config->get('barker.agent.max_profile_bytes', 1_048_576));
        $declared = $response->header('Content-Length');

        if (ctype_digit($declared) && (int) $declared > $limit) {
            throw $this->unreachable($host, 'too_large');
        }

        $stream = $response->toPsrResponse()->getBody();
        $body = '';

        try {
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            while (! $stream->eof()) {
                $body .= $stream->read(self::CHUNK_BYTES);

                if (strlen($body) > $limit) {
                    // Drop the connection rather than drain the rest.
                    $stream->close();

                    throw $this->unreachable($host, 'too_large');
                }
            }
        } catch (ProtocolErrorException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $stream->close();

            throw $this->unreachable($host, 'read_failed', $exception);
        }

        return $body;
    }

    private function profile(string $uri, string $body, string $cacheControl): PlatformProfile
    {
        try {
            $document = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ProtocolErrorException::profileMalformed(previous: $exception);
        }

        $ucp = is_array($document) ? ($document['ucp'] ?? null) : null;

        if (
            ! is_array($document)
            || ! self::isObject($ucp)
            || ! is_string($ucp['version'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $ucp['version']) !== 1
            || ! self::isObject($ucp['services'] ?? null)
            || ! self::isObject($ucp['payment_handlers'] ?? null)
        ) {
            throw ProtocolErrorException::profileMalformed();
        }

        return new PlatformProfile(
            $uri,
            $ucp['version'],
            self::capabilities($ucp['capabilities'] ?? []),
            self::keys($document['keys'] ?? []),
            self::maxAge($cacheControl),
            new DateTimeImmutable,
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private static function capabilities(mixed $capabilities): array
    {
        if (! self::isObject($capabilities)) {
            throw ProtocolErrorException::profileMalformed();
        }

        $valid = [];

        foreach ($capabilities as $name => $entries) {
            if (! is_array($entries) || ! array_is_list($entries)) {
                throw ProtocolErrorException::profileMalformed();
            }

            $valid[(string) $name] = [];

            foreach ($entries as $entry) {
                if (! is_array($entry) || ! is_string($entry['version'] ?? null)) {
                    throw ProtocolErrorException::profileMalformed();
                }

                /** @var array<string, mixed> $entry */
                $valid[(string) $name][] = $entry;
            }
        }

        return $valid;
    }

    /**
     * The JWKs of the key set; entries that are not objects are dropped,
     * since unknown keys never fail a key set.
     *
     * @return list<array<string, mixed>>
     */
    private static function keys(mixed $keys): array
    {
        if (! is_array($keys) || ! array_is_list($keys)) {
            throw ProtocolErrorException::profileMalformed();
        }

        $valid = [];

        foreach ($keys as $key) {
            if (is_array($key) && ! array_is_list($key)) {
                /** @var array<string, mixed> $key */
                $valid[] = $key;
            }
        }

        return $valid;
    }

    /**
     * A JSON object as decoded to an array: `{}` is an empty array, a
     * non-empty list is not an object.
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function unreachable(string $host, string $reason, ?Throwable $previous = null): ProtocolErrorException
    {
        Log::warning('barker.profile_unreachable', ['profile_host' => $host, 'reason' => $reason]);

        return ProtocolErrorException::profileUnreachable(previous: $previous);
    }
}
