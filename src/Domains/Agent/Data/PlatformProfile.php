<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Data;

use DateTimeImmutable;

/**
 * A fetched and validated platform profile: what negotiation reads from
 * it (`ucp.version`, `ucp.capabilities`, `keys`), and how long it may be
 * cached (`Cache-Control: max-age`, 0 when absent or `no-store`).
 */
final readonly class PlatformProfile
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $capabilities  name => entries `{version, spec?, schema?, extends?, config?}`
     * @param  list<array<string, mixed>>  $keys  the JWK Set
     */
    public function __construct(
        public string $uri,
        public string $version,
        public array $capabilities,
        public array $keys,
        public int $maxAge,
        public DateTimeImmutable $fetchedAt,
    ) {}

    /**
     * The profile host, lower-cased.
     */
    public function host(): string
    {
        return AgentHeader::host($this->uri) ?? '';
    }

    /**
     * The profile origin: scheme, host and port.
     */
    public function origin(): string
    {
        return self::originOf($this->uri);
    }

    /**
     * The origin of a URI: `https://host[:port]`, lower-cased.
     */
    public static function originOf(string $uri): string
    {
        $parts = parse_url($uri);

        if ($parts === false) {
            return strtolower($uri);
        }

        return strtolower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * The profile as plain values, for the cache.
     *
     * @return array{uri: string, version: string, capabilities: array<string, list<array<string, mixed>>>, keys: list<array<string, mixed>>, max_age: int, fetched_at: int}
     */
    public function toArray(): array
    {
        return [
            'uri' => $this->uri,
            'version' => $this->version,
            'capabilities' => $this->capabilities,
            'keys' => $this->keys,
            'max_age' => $this->maxAge,
            'fetched_at' => $this->fetchedAt->getTimestamp(),
        ];
    }

    /**
     * The profile `toArray()` gave, or null when the value is not one.
     */
    public static function fromArray(mixed $values): ?self
    {
        if (
            ! is_array($values)
            || ! is_string($values['uri'] ?? null)
            || ! is_string($values['version'] ?? null)
            || ! is_array($values['capabilities'] ?? null)
            || ! is_array($values['keys'] ?? null)
            || ! is_int($values['max_age'] ?? null)
            || ! is_int($values['fetched_at'] ?? null)
        ) {
            return null;
        }

        /** @var array<string, list<array<string, mixed>>> $capabilities */
        $capabilities = $values['capabilities'];
        /** @var list<array<string, mixed>> $keys */
        $keys = array_values($values['keys']);

        return new self(
            $values['uri'],
            $values['version'],
            $capabilities,
            $keys,
            $values['max_age'],
            (new DateTimeImmutable)->setTimestamp($values['fetched_at']),
        );
    }
}
