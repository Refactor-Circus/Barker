<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Support;

use Illuminate\Contracts\Config\Repository;
use JsonException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Support\Base64Url;

/**
 * The opaque `pagination.cursor` of location search: the offset of the
 * next page, bound to the query it came from and signed with the app key,
 * as `base64url({o: offset, f: fingerprint, s: hmac})`. A cursor that was
 * altered or belongs to another query is refused.
 */
final readonly class LocationCursor
{
    public function __construct(private Repository $config) {}

    /**
     * The fingerprint of a query: what it constrains, never the page.
     *
     * @param  array<string, mixed>  $query
     */
    public static function fingerprint(array $query): string
    {
        return hash('sha256', json_encode($query, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function encode(int $offset, string $fingerprint): string
    {
        return Base64Url::encode(json_encode(
            ['o' => $offset, 'f' => $fingerprint, 's' => $this->signature($offset, $fingerprint)],
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * The offset the cursor points at.
     *
     * @throws ProtocolErrorException `invalid_cursor`
     */
    public function decode(string $cursor, string $fingerprint): int
    {
        $json = Base64Url::decode($cursor);

        try {
            $payload = $json === null ? null : json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }

        $offset = is_array($payload) ? ($payload['o'] ?? null) : null;
        $signature = is_array($payload) ? ($payload['s'] ?? null) : null;

        if (! is_int($offset) || $offset < 0 || ! is_string($signature) || ($payload['f'] ?? null) !== $fingerprint
            || ! hash_equals($this->signature($offset, $fingerprint), $signature)) {
            throw ProtocolErrorException::invalidCursor();
        }

        return $offset;
    }

    private function signature(int $offset, string $fingerprint): string
    {
        $key = $this->config->get('app.key', '');

        return Base64Url::encode(hash_hmac('sha256', 'barker.locations|'.$offset.'|'.$fingerprint, is_string($key) ? $key : '', true));
    }
}
