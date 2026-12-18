<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

/**
 * ECDSA signatures between OpenSSL's DER `SEQUENCE {r, s}` and the raw
 * fixed-width `r||s` that RFC 9421 (§3.3.4) and JWS use.
 */
final class EcdsaSignature
{
    /**
     * The raw `r||s` of a DER signature, each left-padded to `$width` bytes,
     * or null when the DER is malformed or an integer does not fit.
     */
    public static function toRaw(string $der, int $width = 32): ?string
    {
        $children = Der::sequence($der);

        if ($children === null || count($children) !== 2) {
            return null;
        }

        $raw = '';

        foreach ($children as [$tag, $value]) {
            $value = ltrim($value, "\0");

            if ($tag !== Der::INTEGER || strlen($value) > $width) {
                return null;
            }

            $raw .= str_pad($value, $width, "\0", STR_PAD_LEFT);
        }

        return $raw;
    }

    /**
     * The DER form of a raw `r||s`, or null when its length is odd or zero.
     */
    public static function toDer(string $raw): ?string
    {
        $length = strlen($raw);

        if ($length === 0 || $length % 2 !== 0) {
            return null;
        }

        $half = intdiv($length, 2);

        return Der::encode(Der::SEQUENCE, self::integer(substr($raw, 0, $half)).self::integer(substr($raw, $half)));
    }

    /**
     * An unsigned big-endian integer as a DER INTEGER: leading zeros
     * dropped, and one zero byte added back when the high bit is set.
     */
    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");

        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0".$bytes;
        }

        return Der::encode(Der::INTEGER, $bytes);
    }
}
