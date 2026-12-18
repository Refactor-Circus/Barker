<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Agent\Support\SafeProfileFetcher;

it('pins the connection and turns off redirects and proxies', function () {
    expect(SafeProfileFetcher::requestOptions('platform.example', 443, '93.184.215.14'))->toBe([
        'allow_redirects' => false,
        'proxy' => '',
        'connect_timeout' => 2,
        'timeout' => 3,
        'curl' => [CURLOPT_RESOLVE => ['platform.example:443:93.184.215.14']],
        'stream' => true,
    ]);
});

it('brackets an IPv6 address in the pin', function () {
    expect(SafeProfileFetcher::requestOptions('platform.example', 8443, '2606:4700::1')['curl'])
        ->toBe([CURLOPT_RESOLVE => ['platform.example:8443:[2606:4700::1]']]);
});

it('reads max-age from Cache-Control', function (string $header, int $maxAge) {
    expect(SafeProfileFetcher::maxAge($header))->toBe($maxAge);
})->with([
    ['public, max-age=300', 300],
    ['max-age=30', 30],
    ['MAX-AGE=600, public', 600],
    ['public', 0],
    ['', 0],
    ['no-store, max-age=300', 0],
    ['no-cache', 0],
]);
