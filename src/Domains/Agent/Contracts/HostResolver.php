<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Contracts;

use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * Resolves a profile host to the addresses the fetcher checks and pins.
 * The default asks DNS; tests bind a fake so no lookup leaves the process.
 */
interface HostResolver
{
    /**
     * Every A and AAAA address of the host, as IP strings; empty when it
     * does not resolve.
     *
     * @return list<string>
     *
     * @throws ProtocolErrorException `invalid_profile_url` for an IP-literal host
     */
    public function resolve(string $host): array;
}
