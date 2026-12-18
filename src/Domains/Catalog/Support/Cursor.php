<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use JsonException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\Base64Url;

/**
 * The opaque search cursor: base64url of `{v: 1, fp, page, offset, sig}`.
 *
 * - `fp` is SHA-256 over the canonical `[query, sorted filters, limit,
 *   context.currency]`, so a cursor only continues the search it came
 *   from; filter keys in another order give the same `fp`.
 * - `page` is the 1-based source page to read next and `offset` the first
 *   unused row on it.
 * - `sig` is an HMAC-SHA256 over the rest with the app key.
 *
 * A cursor with a bad signature, another `fp`, a page outside
 * `[1, max_page]` or an offset outside `[0, limit)` answers 400
 * `invalid_cursor`.
 */
final readonly class Cursor
{
    public const int VERSION = 1;

    public function __construct(
        public int $page,
        public int $offset,
    ) {}

    /**
     * The fingerprint of a search.
     *
     * @param  array<array-key, mixed>  $filters
     */
    public static function fingerprint(?string $query, array $filters, int $limit, ?string $currency): string
    {
        return hash('sha256', (string) json_encode(
            [$query ?? '', self::canonical($filters), $limit, $currency ?? ''],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    public static function encode(string $fingerprint, int $page, int $offset, string $key): string
    {
        $payload = ['v' => self::VERSION, 'fp' => $fingerprint, 'page' => $page, 'offset' => $offset];
        $payload['sig'] = self::signature($fingerprint, $page, $offset, $key);

        return Base64Url::encode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
    }

    /**
     * The position a cursor names, after checking it belongs to this
     * search.
     *
     * @throws ProtocolErrorException `invalid_cursor`
     */
    public static function decode(string $cursor, string $fingerprint, int $limit, int $maxPage, string $key): self
    {
        $json = Base64Url::decode($cursor);

        try {
            $payload = $json === null ? null : json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }

        if (! is_array($payload)
            || ($payload['v'] ?? null) !== self::VERSION
            || ! is_string($payload['fp'] ?? null)
            || ! is_int($payload['page'] ?? null)
            || ! is_int($payload['offset'] ?? null)
            || ! is_string($payload['sig'] ?? null)
        ) {
            throw ProtocolErrorException::invalidCursor();
        }

        $page = $payload['page'];
        $offset = $payload['offset'];

        if (! hash_equals(self::signature($payload['fp'], $page, $offset, $key), $payload['sig'])
            || ! hash_equals($fingerprint, $payload['fp'])
            || $page < 1 || $page > $maxPage
            || $offset < 0 || $offset >= $limit
        ) {
            throw ProtocolErrorException::invalidCursor();
        }

        return new self($page, $offset);
    }

    private static function signature(string $fingerprint, int $page, int $offset, string $key): string
    {
        return Base64Url::encode(hash_hmac('sha256', implode('|', [self::VERSION, $fingerprint, $page, $offset]), $key, true));
    }

    /**
     * Objects with their keys sorted, recursively; lists keep their order.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
