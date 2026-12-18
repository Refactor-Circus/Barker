<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

use Closure;
use RefactorCircus\Barker\Domains\Signing\Exceptions\InvalidSignatureBaseException;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\InnerList;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The RFC 9421 §2.5 signature base of a message: one
 * `"<component>": <value>` line per covered component, in order, then the
 * `"@signature-params"` line holding the serialised Inner List.
 *
 * Derived components: `@method`, `@authority`, `@scheme`, `@target-uri`,
 * `@request-target`, `@path` and `@query` on requests, `@status` on
 * responses. HTTP fields are matched by lowercased name, and multiple
 * values are trimmed and joined with `, `. Component parameters (`sf`,
 * `key`, `bs`, `req`, `name`) are not supported.
 */
final class SignatureBase
{
    /**
     * @throws InvalidSignatureBaseException
     */
    public static function forRequest(Request $request, InnerList $parameters): string
    {
        return self::build($parameters, fn (string $name): ?string => self::requestComponent($request, $name));
    }

    /**
     * @throws InvalidSignatureBaseException
     */
    public static function forResponse(Response $response, InnerList $parameters): string
    {
        return self::build($parameters, fn (string $name): ?string => match ($name) {
            '@status' => (string) $response->getStatusCode(),
            default => str_starts_with($name, '@') ? null : self::field($response->headers, $name),
        });
    }

    /**
     * The value of one component on a request, or null when the request
     * has none.
     */
    public static function requestComponent(Request $request, string $name): ?string
    {
        [$path, $query] = self::target($request);
        $authority = strtolower($request->getHttpHost());

        return match ($name) {
            '@method' => strtoupper($request->getRealMethod()),
            '@authority' => $authority,
            '@scheme' => strtolower($request->getScheme()),
            '@path' => $path,
            '@query' => '?'.($query ?? ''),
            '@request-target' => $path.($query === null ? '' : '?'.$query),
            '@target-uri' => strtolower($request->getScheme()).'://'.$authority.$path.($query === null ? '' : '?'.$query),
            default => str_starts_with($name, '@') ? null : self::field($request->headers, $name),
        };
    }

    /**
     * The raw query of the request, without `?`, or null when it has none.
     */
    public static function rawQuery(Request $request): ?string
    {
        return self::target($request)[1];
    }

    /**
     * @param  Closure(string): ?string  $component
     *
     * @throws InvalidSignatureBaseException
     */
    private static function build(InnerList $parameters, Closure $component): string
    {
        $lines = [];
        $seen = [];

        foreach ($parameters->items as $item) {
            $name = $item->value;

            if (! is_string($name) || $name === '' || $name !== strtolower($name)) {
                throw InvalidSignatureBaseException::because('a component identifier must be a lowercase String.');
            }

            if ($item->parameters !== []) {
                throw InvalidSignatureBaseException::because("component parameters on [{$name}] are not supported.");
            }

            if (isset($seen[$name]) || $name === '@signature-params') {
                throw InvalidSignatureBaseException::because("[{$name}] cannot be covered here.");
            }

            $value = $component($name) ?? throw InvalidSignatureBaseException::because("the message has no [{$name}].");

            if (str_contains($value, "\n") || str_contains($value, "\r")) {
                throw InvalidSignatureBaseException::because("[{$name}] contains a line break.");
            }

            $seen[$name] = true;
            $lines[] = StructuredFields::serializeBareItem($name).': '.$value;
        }

        $lines[] = '"@signature-params": '.StructuredFields::serializeInnerList($parameters);

        return implode("\n", $lines);
    }

    /**
     * An HTTP field's values, trimmed and joined, or null when absent.
     */
    private static function field(HeaderBag $headers, string $name): ?string
    {
        $values = array_map(fn (?string $value): string => trim((string) $value), $headers->all($name));

        return $values === [] ? null : implode(', ', $values);
    }

    /**
     * The request target as sent, split into its path (`/` when empty) and
     * query (null when there is no `?`). Symfony's own getters normalise
     * the query, which would break the signature.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function target(Request $request): array
    {
        $target = $request->server->get('REQUEST_URI');
        $target = is_string($target) && $target !== '' ? $target : $request->getRequestUri();

        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/?]*#i', $target, $match) === 1) {
            $target = substr($target, strlen($match[0]));
        }

        $parts = explode('?', $target, 2);
        $path = $parts[0] === '' ? '/' : $parts[0];

        return [$path, $parts[1] ?? null];
    }
}
