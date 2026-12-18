<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Agent\Contracts\PlatformRegistry;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;

/**
 * The platform registry from config:
 *
 * - `agent.trust`: `allow_all` (default) accepts any well-formed profile;
 *   `allowlist` accepts only `agent.trusted_profiles`;
 * - `agent.trusted_profiles`: pre-approved profile URIs, which also skip
 *   the discovery rate limit.
 *
 * URIs compare with scheme and host lower-cased and a trailing slash
 * ignored.
 */
final readonly class ConfigPlatformRegistry implements PlatformRegistry
{
    public const string ALLOW_ALL = 'allow_all';

    public const string ALLOWLIST = 'allowlist';

    public function __construct(private Repository $config) {}

    /**
     * @throws InvalidConfigurationException on an unknown `agent.trust`
     */
    public function allows(string $profileUri): bool
    {
        return match ($this->config->get('barker.agent.trust', self::ALLOW_ALL)) {
            null, '', self::ALLOW_ALL => true,
            self::ALLOWLIST => $this->isTrusted($profileUri),
            default => throw InvalidConfigurationException::forKey(
                'barker.agent.trust',
                sprintf('use %s or %s.', self::ALLOW_ALL, self::ALLOWLIST),
            ),
        };
    }

    public function isTrusted(string $profileUri): bool
    {
        $trusted = $this->config->get('barker.agent.trusted_profiles', []);
        $profileUri = self::normalise($profileUri);

        foreach (is_array($trusted) ? $trusted : [] as $entry) {
            if (is_string($entry) && self::normalise($entry) === $profileUri) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $uri): string
    {
        $parts = parse_url(trim($uri));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return trim($uri);
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host'])
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .rtrim($parts['path'] ?? '', '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
