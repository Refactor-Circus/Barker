<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Data;

use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\Ip;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\Item;

/**
 * The platform's identity on a request: `UCP-Agent: profile="https://…"`,
 * an RFC 8941 Dictionary whose `profile` member is a String, or MCP's
 * `meta["ucp-agent"].profile`.
 *
 * The profile must be an absolute `https` URL with a host, no userinfo and
 * no fragment, at most 2,048 characters. Anything else answers 400
 * `invalid_profile_url`.
 */
final class AgentHeader
{
    public const string HEADER = 'UCP-Agent';

    public const int MAX_LENGTH = 2048;

    /**
     * The profile URI of a `UCP-Agent` header value.
     *
     * @throws ProtocolErrorException `invalid_profile_url`
     */
    public static function parse(string $header): string
    {
        try {
            $dictionary = StructuredFields::parseDictionary($header);
        } catch (InvalidStructuredFieldException) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        $profile = $dictionary['profile'] ?? null;

        if (! $profile instanceof Item || ! is_string($profile->value)) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        return self::validate($profile->value);
    }

    /**
     * The profile URI as given, once it is an acceptable one.
     *
     * @throws ProtocolErrorException `invalid_profile_url`
     */
    public static function validate(mixed $uri): string
    {
        if (! is_string($uri) || $uri === '' || strlen($uri) > self::MAX_LENGTH || preg_match('/[\s\x00-\x1F\x7F]/', $uri) === 1) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        $parts = parse_url($uri);

        if (
            $parts === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || str_contains($uri, '#')
            || ! str_starts_with(strtolower($uri), 'https://')
        ) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        return $uri;
    }

    /**
     * The lower-cased host of a profile URI, without IPv6 brackets.
     */
    public static function host(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower(trim($host, '[]')) : null;
    }

    /**
     * Whether the host is a DNS name (RFC 1123 labels, at least two of
     * them), not an IP literal.
     */
    public static function isHostname(string $host): bool
    {
        if (Ip::isValid(trim($host, '[]')) || strlen($host) > 253) {
            return false;
        }

        return preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $host) === 1;
    }
}
