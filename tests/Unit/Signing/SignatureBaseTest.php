<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Signing\Exceptions\InvalidSignatureBaseException;
use RefactorCircus\Barker\Domains\Signing\Support\SignatureBase;
use Symfony\Component\HttpFoundation\Response;

it('reproduces the RFC 9421 B.2.4 response signature base', function (): void {
    $response = new Response('{"message": "good dog"}', 200, [
        'Date' => 'Tue, 20 Apr 2021 02:07:56 GMT',
        'Content-Type' => 'application/json',
        'Content-Digest' => 'sha-512=:mEWXIS7MaLRuGgxOBdODa3xqM1XdEvxoYhvlCFJ41QJgJc4GTsPp29l5oGX69wWdXymyU0rjJuahq4l5aGgfLQ==:',
        'Content-Length' => '23',
    ]);
    $params = signatureInputParams('sig-b24=("@status" "content-type" "content-digest" "content-length");created=1618884473;keyid="test-key-ecc-p256"', 'sig-b24');

    expect(SignatureBase::forResponse($response, $params))->toBe(implode("\n", [
        '"@status": 200',
        '"content-type": application/json',
        '"content-digest": sha-512=:mEWXIS7MaLRuGgxOBdODa3xqM1XdEvxoYhvlCFJ41QJgJc4GTsPp29l5oGX69wWdXymyU0rjJuahq4l5aGgfLQ==:',
        '"content-length": 23',
        '"@signature-params": ("@status" "content-type" "content-digest" "content-length");created=1618884473;keyid="test-key-ecc-p256"',
    ]));
});

it('reproduces the RFC 9421 B.2.6 request signature base', function (): void {
    $params = signatureInputParams('sig-b26=("date" "@method" "@path" "@authority" "content-type" "content-length");created=1618884473;keyid="test-key-ed25519"', 'sig-b26');

    expect(SignatureBase::forRequest(rfc9421TestRequest(), $params))->toBe(implode("\n", [
        '"date": Tue, 20 Apr 2021 02:07:55 GMT',
        '"@method": POST',
        '"@path": /foo',
        '"@authority": example.com',
        '"content-type": application/json',
        '"content-length": 18',
        '"@signature-params": ("date" "@method" "@path" "@authority" "content-type" "content-length");created=1618884473;keyid="test-key-ed25519"',
    ]));
});

it('derives each request component from the request as sent', function (string $component, string $value): void {
    expect(SignatureBase::requestComponent(rfc9421TestRequest(), $component))->toBe($value);
})->with([
    ['@method', 'POST'],
    ['@authority', 'example.com'],
    ['@scheme', 'http'],
    ['@path', '/foo'],
    ['@query', '?param=Value&Pet=dog'],
    ['@request-target', '/foo?param=Value&Pet=dog'],
    ['@target-uri', 'http://example.com/foo?param=Value&Pet=dog'],
]);

it('keeps the raw query order and encoding, and the authority port', function (): void {
    $request = Request::create('https://Shop.Test:8443/catalog/search?b=2&a=%2F', 'GET');

    expect(SignatureBase::requestComponent($request, '@query'))->toBe('?b=2&a=%2F')
        ->and(SignatureBase::requestComponent($request, '@authority'))->toBe('shop.test:8443')
        ->and(SignatureBase::requestComponent($request, '@target-uri'))->toBe('https://shop.test:8443/catalog/search?b=2&a=%2F')
        ->and(SignatureBase::requestComponent(Request::create('https://shop.test/x'), '@query'))->toBe('?')
        ->and(SignatureBase::rawQuery(Request::create('https://shop.test/x')))->toBeNull();
});

it('trims and joins repeated fields', function (): void {
    $request = Request::create('https://shop.test/x');
    $request->headers->set('X-Example', ['  one ', 'two  ']);

    expect(SignatureBase::requestComponent($request, 'x-example'))->toBe('one, two')
        ->and(SignatureBase::requestComponent($request, '@status'))->toBeNull();
});

it('refuses a base it cannot build', function (string $input): void {
    SignatureBase::forRequest(rfc9421TestRequest(), signatureInputParams($input, 'sig'));
})->throws(InvalidSignatureBaseException::class)->with([
    'missing field' => ['sig=("x-missing")'],
    'duplicate' => ['sig=("@method" "@method")'],
    'component parameters' => ['sig=("content-type";sf)'],
    'uppercase' => ['sig=("Content-Type")'],
    'not a string' => ['sig=(token)'],
    '@status on a request' => ['sig=("@status")'],
    '@signature-params' => ['sig=("@signature-params")'],
]);
