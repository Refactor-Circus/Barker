<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Catalog\Support\Cursor;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\Base64Url;

const CURSOR_TEST_KEY = 'cursor-test-key';

function cursorFingerprint(): string
{
    return Cursor::fingerprint('boots', ['price' => ['min' => 1, 'max' => 9]], 3, 'USD');
}

it('round-trips a position', function () {
    $cursor = Cursor::encode(cursorFingerprint(), 4, 2, CURSOR_TEST_KEY);

    expect(Cursor::decode($cursor, cursorFingerprint(), 3, 100, CURSOR_TEST_KEY))->toEqual(new Cursor(4, 2));
});

it('fingerprints filters regardless of key order but not list order', function () {
    $fingerprint = Cursor::fingerprint('boots', ['categories' => ['a', 'b'], 'price' => ['min' => 1, 'max' => 9]], 3, 'USD');

    expect(Cursor::fingerprint('boots', ['price' => ['max' => 9, 'min' => 1], 'categories' => ['a', 'b']], 3, 'USD'))->toBe($fingerprint)
        ->and(Cursor::fingerprint('boots', ['price' => ['max' => 9, 'min' => 1], 'categories' => ['b', 'a']], 3, 'USD'))->not->toBe($fingerprint);
});

it('fingerprints the query, limit and currency', function (?string $query, int $limit, ?string $currency) {
    expect(Cursor::fingerprint($query, ['price' => ['min' => 1, 'max' => 9]], $limit, $currency))->not->toBe(cursorFingerprint());
})->with([
    'query' => ['shoes', 3, 'USD'],
    'limit' => ['boots', 4, 'USD'],
    'currency' => ['boots', 3, 'EUR'],
]);

it('refuses a cursor it cannot trust', function (Closure $cursor, int $limit, int $maxPage) {
    expect(fn () => Cursor::decode($cursor(), cursorFingerprint(), $limit, $maxPage, CURSOR_TEST_KEY))
        ->toThrow(fn (ProtocolErrorException $exception) => expect($exception->getMessage())->not->toBe(''));
})->with([
    'another key' => [fn () => Cursor::encode(cursorFingerprint(), 2, 0, 'other-key'), 3, 100],
    'another search' => [fn () => Cursor::encode(Cursor::fingerprint('shoes', [], 3, 'USD'), 2, 0, CURSOR_TEST_KEY), 3, 100],
    'a page past max_page' => [fn () => Cursor::encode(cursorFingerprint(), 101, 0, CURSOR_TEST_KEY), 3, 100],
    'page zero' => [fn () => Cursor::encode(cursorFingerprint(), 0, 0, CURSOR_TEST_KEY), 3, 100],
    'an offset at the limit' => [fn () => Cursor::encode(cursorFingerprint(), 2, 3, CURSOR_TEST_KEY), 3, 100],
    'a negative offset' => [fn () => Cursor::encode(cursorFingerprint(), 2, -1, CURSOR_TEST_KEY), 3, 100],
    'not base64url' => [fn () => '%%%', 3, 100],
    'not JSON' => [fn () => Base64Url::encode('nope'), 3, 100],
    'a string page' => [fn () => Base64Url::encode((string) json_encode(['v' => 1, 'fp' => cursorFingerprint(), 'page' => '2', 'offset' => 0, 'sig' => 'x'])), 3, 100],
]);
