<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use RefactorCircus\Barker\Support\Ip;

/**
 * Whether an address is one a profile fetch may connect to: a valid IP
 * outside the RFC 6890 special-purpose registries (IPv4 and IPv6), which
 * cover loopback, private, link-local (including cloud metadata at
 * 169.254.169.254), shared, documentation, benchmarking, multicast,
 * reserved and translated ranges.
 */
final class AddressPolicy
{
    /**
     * @var list<string>
     */
    public const array SPECIAL_IPV4 = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.31.196.0/24',
        '192.52.193.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '192.175.48.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '255.255.255.255/32',
    ];

    /**
     * @var list<string>
     */
    public const array SPECIAL_IPV6 = [
        '::/128',
        '::1/128',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        '5f00::/16',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    public static function isPublic(string $ip): bool
    {
        $ip = trim($ip, '[]');

        if (! Ip::isValid($ip)) {
            return false;
        }

        return ! Ip::inAny($ip, Ip::isIpv6($ip) ? self::SPECIAL_IPV6 : self::SPECIAL_IPV4);
    }
}
