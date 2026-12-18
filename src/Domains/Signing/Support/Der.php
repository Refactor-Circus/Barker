<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

/**
 * The few DER (X.690) pieces the keys and signatures need: reading the
 * children of a SEQUENCE and writing a tag-length-value. Not a general
 * ASN.1 codec.
 */
final class Der
{
    public const int INTEGER = 0x02;

    public const int BIT_STRING = 0x03;

    public const int OCTET_STRING = 0x04;

    public const int OBJECT_IDENTIFIER = 0x06;

    public const int SEQUENCE = 0x30;

    /**
     * The children of the SEQUENCE that makes up the whole input, as
     * `[tag, value]` pairs, or null when the input is not exactly one
     * well-formed SEQUENCE.
     *
     * @return list<array{0: int, 1: string}>|null
     */
    public static function sequence(string $der): ?array
    {
        $offset = 0;
        $outer = self::read($der, $offset);

        if ($outer === null || $outer[0] !== self::SEQUENCE || $offset !== strlen($der)) {
            return null;
        }

        $children = [];
        $offset = 0;

        while ($offset < strlen($outer[1])) {
            $child = self::read($outer[1], $offset);

            if ($child === null) {
                return null;
            }

            $children[] = $child;
        }

        return $children;
    }

    /**
     * One tag-length-value.
     *
     * @param  int<0, 255>  $tag
     */
    public static function encode(int $tag, string $value): string
    {
        $length = strlen($value);

        if ($length < 0x80) {
            return chr($tag).chr($length).$value;
        }

        $bytes = ltrim(pack('N', $length), "\0");

        return chr($tag).pack('C', 0x80 | strlen($bytes)).$bytes.$value;
    }

    /**
     * The tag and value at `$offset`, moving the offset past it.
     *
     * @return array{0: int, 1: string}|null
     */
    private static function read(string $der, int &$offset): ?array
    {
        if ($offset + 2 > strlen($der)) {
            return null;
        }

        $tag = ord($der[$offset]);
        $length = ord($der[$offset + 1]);
        $offset += 2;

        if ($length >= 0x80) {
            $count = $length & 0x7F;

            if ($count === 0 || $count > 4 || $offset + $count > strlen($der)) {
                return null;
            }

            $length = 0;

            for ($i = 0; $i < $count; $i++) {
                $length = ($length << 8) | ord($der[$offset + $i]);
            }

            $offset += $count;
        }

        if ($offset + $length > strlen($der)) {
            return null;
        }

        $value = substr($der, $offset, $length);
        $offset += $length;

        return [$tag, $value];
    }
}
