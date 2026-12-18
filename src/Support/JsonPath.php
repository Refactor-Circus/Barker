<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support;

/**
 * Turns a Laravel validation key (`filters.price.min`, `ids.3`) into the
 * RFC 9535 normalized-style path a UCP message carries
 * (`$.filters.price.min`, `$.ids[3]`). Segments that are not plain member
 * names (`Request-Id`) use bracket notation: `$.headers['Request-Id']`.
 */
final class JsonPath
{
    /**
     * @param  string  $root  the path the key is relative to, e.g. `$` or `$.catalog`
     */
    public static function fromKey(string $key, string $root = '$'): string
    {
        $path = $root;

        if ($key === '') {
            return $path;
        }

        foreach (explode('.', $key) as $segment) {
            $path .= self::segment($segment);
        }

        return $path;
    }

    /**
     * One segment: `[3]` for a list index, `.name` for a member-name
     * shorthand, `['other']` for anything else.
     */
    public static function segment(string $segment): string
    {
        if (preg_match('/^(0|[1-9][0-9]*)$/', $segment) === 1) {
            return '['.$segment.']';
        }

        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $segment) === 1) {
            return '.'.$segment;
        }

        return "['".str_replace(['\\', "'"], ['\\\\', "\\'"], $segment)."']";
    }
}
