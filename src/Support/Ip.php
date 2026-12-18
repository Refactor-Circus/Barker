<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support;

/**
 * IPv4 and IPv6 address checks and CIDR matching, on the packed binary
 * form so `::ffff:10.0.0.1` and `fc00::/7` compare bit by bit.
 */
final class Ip
{
    public static function isValid(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP) !== false;
    }

    public static function isIpv6(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /**
     * Whether the address lies in the range (`10.0.0.0/8`, `fe80::/10`, or
     * a bare address for an exact match). Addresses and ranges of different
     * families never match; an invalid address or range never matches.
     */
    public static function inRange(string $address, string $cidr): bool
    {
        [$network, $bits] = str_contains($cidr, '/') ? explode('/', $cidr, 2) : [$cidr, null];

        $address = self::pack($address);
        $network = self::pack($network);

        if ($address === null || $network === null || strlen($address) !== strlen($network)) {
            return false;
        }

        $length = strlen($address) * 8;

        if ($bits === null) {
            $prefix = $length;
        } elseif (preg_match('/^\d{1,3}$/', $bits) === 1 && (int) $bits <= $length) {
            $prefix = (int) $bits;
        } else {
            return false;
        }

        $bytes = intdiv($prefix, 8);

        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        $remaining = $prefix % 8;

        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /**
     * Whether the address lies in any of the ranges.
     *
     * @param  iterable<string>  $ranges
     */
    public static function inAny(string $address, iterable $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::inRange($address, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function pack(string $address): ?string
    {
        if (! self::isValid(trim($address, '[]'))) {
            return null;
        }

        $packed = inet_pton(trim($address, '[]'));

        return $packed === false ? null : $packed;
    }
}
