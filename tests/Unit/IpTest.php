<?php

declare(strict_types=1);

use RefactorCircus\Barker\Support\Ip;

it('matches IPv4 ranges', function (string $address, string $range, bool $matches) {
    expect(Ip::inRange($address, $range))->toBe($matches);
})->with([
    ['127.0.0.1', '127.0.0.0/8', true],
    ['10.255.255.255', '10.0.0.0/8', true],
    ['11.0.0.0', '10.0.0.0/8', false],
    ['172.16.0.1', '172.16.0.0/12', true],
    ['172.31.255.255', '172.16.0.0/12', true],
    ['172.32.0.0', '172.16.0.0/12', false],
    ['192.168.1.1', '192.168.0.0/16', true],
    ['169.254.169.254', '169.254.0.0/16', true],
    ['100.64.0.1', '100.64.0.0/10', true],
    ['100.128.0.1', '100.64.0.0/10', false],
    ['0.1.2.3', '0.0.0.0/8', true],
    ['8.8.8.8', '0.0.0.0/0', true],
    ['8.8.8.8', '8.8.8.8', true],
    ['8.8.8.9', '8.8.8.8/32', false],
]);

it('matches IPv6 ranges', function (string $address, string $range, bool $matches) {
    expect(Ip::inRange($address, $range))->toBe($matches);
})->with([
    ['::1', '::1/128', true],
    ['::2', '::1/128', false],
    ['fc00::1', 'fc00::/7', true],
    ['fdff:ffff::1', 'fc00::/7', true],
    ['fe00::1', 'fc00::/7', false],
    ['fe80::1', 'fe80::/10', true],
    ['febf::1', 'fe80::/10', true],
    ['fec0::1', 'fe80::/10', false],
    ['::ffff:10.0.0.1', '::ffff:0:0/96', true],
    ['2001:4860:4860::8888', '::ffff:0:0/96', false],
    ['[::1]', '::1/128', true],
]);

it('never matches across families or on bad input', function (string $address, string $range) {
    expect(Ip::inRange($address, $range))->toBeFalse();
})->with([
    ['10.0.0.1', '::/0'],
    ['::1', '0.0.0.0/0'],
    ['not-an-ip', '10.0.0.0/8'],
    ['10.0.0.1', 'not-a-range/8'],
    ['10.0.0.1', '10.0.0.0/33'],
    ['10.0.0.1', '10.0.0.0/x'],
]);

it('matches any of a set of ranges', function () {
    expect(Ip::inAny('192.168.0.5', ['10.0.0.0/8', '192.168.0.0/16']))->toBeTrue()
        ->and(Ip::inAny('8.8.8.8', ['10.0.0.0/8', '192.168.0.0/16']))->toBeFalse();
});

it('tells address families apart', function () {
    expect(Ip::isValid('10.0.0.1'))->toBeTrue()
        ->and(Ip::isValid('nope'))->toBeFalse()
        ->and(Ip::isIpv6('::1'))->toBeTrue()
        ->and(Ip::isIpv6('10.0.0.1'))->toBeFalse();
});
