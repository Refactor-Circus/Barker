<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use Psr\Log\LoggerInterface;
use RefactorCircus\Barker\Domains\Identity\Contracts\AgentBinding;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;

/**
 * Identity binding from config (D-B9): `identity.binding.clients` maps an
 * OAuth `client_id` to the platform profiles it may act for, each a full
 * profile URI or a bare host.
 *
 * - `registered` (default): a mapped client must match; an unmapped one is
 *   allowed, with a `barker.binding_unverified` log line.
 * - `strict`: unmapped clients are refused too.
 * - `off`: no check.
 */
final class ConfigAgentBinding implements AgentBinding
{
    public const string REGISTERED = 'registered';

    public const string STRICT = 'strict';

    public const string OFF = 'off';

    public function __construct(
        private readonly Repository $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws InvalidConfigurationException on an unknown mode
     */
    public function allows(Identity $identity, string $profileUri): bool
    {
        $mode = $this->mode();

        if ($mode === self::OFF) {
            return true;
        }

        $allowed = $identity->clientId === null ? null : $this->clientProfiles($identity->clientId);

        if ($allowed === null) {
            if ($mode === self::STRICT) {
                return false;
            }

            $this->logger->info('barker.binding_unverified', [
                'client_id' => $identity->clientId,
                'profile_host' => $this->host($profileUri),
            ]);

            return true;
        }

        foreach ($allowed as $entry) {
            if ($this->matches($entry, $profileUri)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return self::REGISTERED|self::STRICT|self::OFF
     *
     * @throws InvalidConfigurationException
     */
    private function mode(): string
    {
        return match ($this->config->get('barker.identity.binding.mode', self::REGISTERED)) {
            null, '', self::REGISTERED => self::REGISTERED,
            self::STRICT => self::STRICT,
            self::OFF => self::OFF,
            default => throw InvalidConfigurationException::forKey(
                'barker.identity.binding.mode',
                sprintf('use %s, %s or %s.', self::REGISTERED, self::STRICT, self::OFF),
            ),
        };
    }

    /**
     * The profiles a mapped client may act for; null when it is unmapped.
     *
     * @return list<string>|null
     */
    private function clientProfiles(string $clientId): ?array
    {
        $clients = $this->config->get('barker.identity.binding.clients', []);

        if (! is_array($clients) || ! array_key_exists($clientId, $clients)) {
            return null;
        }

        $profiles = $clients[$clientId];

        return array_values(array_filter(is_array($profiles) ? $profiles : [$profiles], fn (mixed $entry): bool => is_string($entry) && $entry !== ''));
    }

    /**
     * A URI entry matches the profile URI exactly (scheme and host case-
     * insensitively, a trailing slash ignored); a host entry matches its
     * host.
     */
    private function matches(string $entry, string $profileUri): bool
    {
        if (! str_contains($entry, '://')) {
            return strtolower(trim($entry)) === $this->host($profileUri);
        }

        return $this->normalise($entry) === $this->normalise($profileUri);
    }

    private function host(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    private function normalise(string $uri): string
    {
        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $uri;
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host'])
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .rtrim($parts['path'] ?? '', '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
