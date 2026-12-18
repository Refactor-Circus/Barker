<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Signing\Support\ContentDigest;

it('creates the RFC 9530 sha-256 digest', function (string $body, string $header): void {
    expect(ContentDigest::create($body))->toBe($header)
        ->and(ContentDigest::verify($header, $body))->toBeTrue();
})->with([
    'B.1 {"hello": "world"}' => ["{\"hello\": \"world\"}\n", 'sha-256=:RK/0qy18MlBSVnWgjwz6lZEWjP/lF5HF9bvEF8FabDg=:'],
    'B.2 empty content' => ['', 'sha-256=:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=:'],
]);

it('verifies the RFC 9530 §2 sha-512 and multi-algorithm examples', function (): void {
    $body = "{\"hello\": \"world\"}\n";

    expect(ContentDigest::verify('sha-512=:YMAam51Jz/jOATT6/zvHrLVgOYTGFy1d6GJiOHTohq4yP+pgk4vf2aCsyRZOtw8MjkM7iw7yZ/WkppmM44T3qg==:', $body))->toBeTrue()
        ->and(ContentDigest::create($body, ContentDigest::SHA512))->toBe('sha-512=:YMAam51Jz/jOATT6/zvHrLVgOYTGFy1d6GJiOHTohq4yP+pgk4vf2aCsyRZOtw8MjkM7iw7yZ/WkppmM44T3qg==:');
});

it('verifies the RFC 9421 test-request digest', function (): void {
    expect(ContentDigest::verify('sha-512=:WZDPaVn/7XgHaAy8pmojAkGWoRx2UFChF41A2svX+TaPm+AbwAgBWnrIiYllu7BNNyealdVLvRwEmTHWXvJwew==:', '{"hello": "world"}'))->toBeTrue();
});

it('fails when any known digest mismatches', function (): void {
    $header = 'sha-256=:RK/0qy18MlBSVnWgjwz6lZEWjP/lF5HF9bvEF8FabDg=:, sha-512=:YMAam51Jz/jOATT6/zvHrLVgOYTGFy1d6GJiOHTohq4yP+pgk4vf2aCsyRZOtw8MjkM7iw7yZ/WkppmM44T3qg==:';

    expect(ContentDigest::verify($header, "{\"hello\": \"world\"}\n"))->toBeTrue()
        ->and(ContentDigest::verify($header, '{"hello": "world"}'))->toBeFalse();
});

it('ignores unknown algorithms, leaving the digest unverified when they are all there is', function (): void {
    expect(ContentDigest::verify('unixsum=:GQU=:', 'anything'))->toBeNull()
        ->and(ContentDigest::verify('unixsum=:GQU=:, sha-256=:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=:', ''))->toBeTrue()
        ->and(ContentDigest::parse('unixsum=:GQU=:, sha-256=:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=:'))->toHaveKeys(['sha-256'])->not->toHaveKey('unixsum');
});

it('treats a malformed header as a mismatch', function (string $header): void {
    expect(ContentDigest::verify($header, 'body'))->toBeFalse();
})->with([
    'not a dictionary' => ['sha-256 = nope'],
    'not a byte sequence' => ['sha-256="abc"'],
]);
