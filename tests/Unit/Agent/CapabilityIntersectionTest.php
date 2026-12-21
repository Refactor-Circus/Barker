<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Support\CapabilityIntersection;

it('keeps the capabilities both sides list, at the highest shared version', function () {
    $business = [
        'dev.ucp.shopping.catalog.search' => [['version' => '2026-01-11'], ['version' => '2026-08-25']],
        'dev.ucp.shopping.catalog.lookup' => [['version' => '2026-08-25']],
        'dev.ucp.common.location.search' => [['version' => '2026-08-25']],
    ];
    $platform = [
        'dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25'], ['version' => '2026-01-11'], ['version' => '2027-01-01']],
        'dev.ucp.shopping.catalog.lookup' => [['version' => '2026-01-11']],
        'dev.ucp.shopping.checkout' => [['version' => '2026-08-25']],
    ];

    expect(CapabilityIntersection::intersect($business, $platform))->toBe([
        'dev.ucp.shopping.catalog.search' => '2026-08-25',
    ]);
});

it('prunes extensions whose parents are gone, until stable', function () {
    $business = [
        'dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']],
        'com.example.a' => [['version' => '2026-08-25', 'extends' => 'dev.ucp.shopping.checkout']],
        'com.example.b' => [['version' => '2026-08-25', 'extends' => ['com.example.a']]],
        'com.example.c' => [['version' => '2026-08-25', 'extends' => ['dev.ucp.shopping.checkout', 'dev.ucp.shopping.catalog.search']]],
    ];
    $platform = [
        'dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']],
        'com.example.a' => [['version' => '2026-08-25']],
        'com.example.b' => [['version' => '2026-08-25']],
        'com.example.c' => [['version' => '2026-08-25']],
    ];

    expect(CapabilityIntersection::intersect($business, $platform))->toBe([
        'dev.ucp.shopping.catalog.search' => '2026-08-25',
        'com.example.c' => '2026-08-25',
    ]);
});

it('ignores entries that are not capability entries', function () {
    expect(CapabilityIntersection::intersect(
        ['dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']]],
        ['dev.ucp.shopping.catalog.search' => ['2026-08-25', ['spec' => 'x']]],
    ))->toBe([]);
});
