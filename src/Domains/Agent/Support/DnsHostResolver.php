<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use RefactorCircus\Barker\Domains\Agent\Contracts\HostResolver;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\Ip;

/**
 * Resolves through the system resolver: A and AAAA records with
 * `dns_get_record()`, falling back to `gethostbynamel()` (IPv4) when that
 * finds none. IP-literal hosts are refused, never resolved.
 */
final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $host = strtolower(trim($host, '[]'));

        if (Ip::isValid($host)) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        foreach (is_array($records) ? $records : [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address) && Ip::isValid($address)) {
                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            $fallback = @gethostbynamel($host);
            $addresses = is_array($fallback) ? $fallback : [];
        }

        return array_values(array_unique($addresses));
    }
}
