<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support;

/**
 * Unpadded base64url (RFC 4648 §5), as JWK members, thumbprints and cursors
 * use it.
 */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * The decoded bytes, or null when the input is not base64url.
     */
    public static function decode(string $encoded): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $encoded) !== 1 || strlen($encoded) % 4 === 1) {
            return null;
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
