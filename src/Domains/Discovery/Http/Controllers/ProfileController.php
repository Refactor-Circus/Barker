<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Discovery\Http\Controllers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RefactorCircus\Barker\Domains\Discovery\Actions\BuildProfileAction;

/**
 * `GET /.well-known/ucp`: the business profile, public and cacheable.
 *
 * The body is serialised once; its strong `ETag` is the quoted sha256 of
 * those bytes, and an `If-None-Match` naming it (or `*`) answers 304 with
 * no body. It never redirects.
 */
final class ProfileController
{
    public function __invoke(Request $request, BuildProfileAction $profile, Repository $config): Response
    {
        $body = json_encode($profile->execute(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $etag = '"'.hash('sha256', $body).'"';
        $maxAge = $config->get('barker.discovery.max_age', 300);

        $headers = [
            'Cache-Control' => sprintf('public, max-age=%d', is_numeric($maxAge) ? (int) $maxAge : 300),
            'ETag' => $etag,
            'Vary' => 'Accept-Encoding',
        ];

        if ($this->matches($request->headers->get('If-None-Match'), $etag)) {
            return new Response('', 304, $headers);
        }

        return new Response($body, 200, [...$headers, 'Content-Type' => 'application/json']);
    }

    /**
     * Whether `If-None-Match` names the ETag: `*`, or a list of tags
     * compared weakly (RFC 9110 §13.1.2).
     */
    private function matches(?string $header, string $etag): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '*' || (str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate) === $etag) {
                return true;
            }
        }

        return false;
    }
}
