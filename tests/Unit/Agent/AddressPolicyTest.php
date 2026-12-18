<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Support\AddressPolicy;

it('allows public addresses', function (string $ip) {
    expect(AddressPolicy::isPublic($ip))->toBeTrue();
})->with([
    '93.184.215.14',
    '8.8.8.8',
    '1.1.1.1',
    '172.32.0.1',
    '100.128.0.1',
    '2606:4700:4700::1111',
    '2a00:1450:4001:80b::200e',
    '[2606:4700:4700::1111]',
]);

it('refuses RFC 6890 special-purpose addresses', function (string $ip) {
    expect(AddressPolicy::isPublic($ip))->toBeFalse();
})->with([
    'this network' => '0.1.2.3',
    'private 10/8' => '10.0.0.1',
    'shared 100.64/10' => '100.64.0.1',
    'loopback' => '127.0.0.1',
    'loopback high' => '127.255.255.254',
    'link local, cloud metadata' => '169.254.169.254',
    'private 172.16/12' => '172.31.255.255',
    'IETF assignments' => '192.0.0.8',
    'TEST-NET-1' => '192.0.2.1',
    '6to4 relay' => '192.88.99.1',
    'private 192.168/16' => '192.168.1.1',
    'benchmarking' => '198.19.0.1',
    'TEST-NET-2' => '198.51.100.7',
    'TEST-NET-3' => '203.0.113.9',
    'multicast' => '224.0.0.1',
    'reserved' => '240.0.0.1',
    'broadcast' => '255.255.255.255',
    'unspecified v6' => '::',
    'loopback v6' => '::1',
    'v4-mapped loopback' => '::ffff:127.0.0.1',
    'v4-mapped public' => '::ffff:8.8.8.8',
    'NAT64' => '64:ff9b::808:808',
    'local NAT64' => '64:ff9b:1::1',
    'discard-only' => '100::1',
    'IETF protocol assignments' => '2001::1',
    'documentation v6' => '2001:db8::1',
    '6to4' => '2002:c000:0204::1',
    'unique local' => 'fc00::1',
    'unique local fd' => 'fd12:3456::1',
    'link local v6' => 'fe80::1',
    'multicast v6' => 'ff02::1',
    'not an address' => 'platform.example',
    'empty' => '',
]);
