<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyType;
use RefactorCircus\Barker\Domains\Signing\Support\ConfigKeyStore;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageSigner;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\InnerList;

/*
|--------------------------------------------------------------------------
| Signing helpers
|--------------------------------------------------------------------------
|
| Test keys made once per process, their public JWKs, and requests signed
| the way a UCP platform signs them.
|
*/

/**
 * A private key PEM of the type (`ec` or `ed25519`), made once per process.
 */
function testSigningKeyPem(string $type = 'ec'): string
{
    /** @var array<string, string> $pems */
    static $pems = [];

    return $pems[$type] ??= SigningKey::generatePem(KeyType::from($type));
}

/**
 * The public JWK the profile would publish for the PEM:
 * `{kid, kty, crv, x, y?, use, alg}`.
 *
 * @return array{kid: string, kty: string, crv: string, x: string, y?: string, use: 'sig', alg: string}
 */
function publicJwkFor(string $pem): array
{
    return SigningKey::fromPem($pem)->publicJwk();
}

/**
 * Sign the request in place with the PEM, as a platform would: adds
 * `Content-Digest` (with a body), `Signature-Input` and `Signature`, with
 * `keyid` set to `$kid` (pass the key's own kid from `publicJwkFor()` to
 * verify, or another to provoke `key_not_found`). The components default
 * to UCP's required set for the request.
 *
 * @param  list<string>|null  $components
 * @param  array<string, int|string|bool>  $parameters  signature parameters over `created` and `keyid`, e.g. `expires` or `tag`
 */
function signTestRequest(Request $request, string $pem, string $kid, ?array $components = null, array $parameters = []): void
{
    (new HttpMessageSigner(new ConfigKeyStore))->signRequest(
        $request,
        $components,
        SigningKey::fromPem($pem),
        [...['keyid' => $kid], ...$parameters],
    );
}

/**
 * The headers to send for a signed request through the test client:
 * the given headers plus `Content-Digest`, `Signature-Input` and
 * `Signature`. Sign the exact URI, method and body the test sends.
 *
 * @param  array<string, string>  $headers
 * @param  list<string>|null  $components
 * @param  array<string, int|string|bool>  $parameters
 * @return array<string, string>
 */
function signedTestHeaders(string $method, string $uri, string $body, array $headers, string $pem, ?string $kid = null, ?array $components = null, array $parameters = []): array
{
    $server = [];

    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
    }

    $request = Request::create($uri, $method, [], [], [], $server, $body);

    signTestRequest($request, $pem, $kid ?? publicJwkFor($pem)['kid'], $components, $parameters);

    return [
        ...$headers,
        'Signature-Input' => (string) $request->headers->get('Signature-Input'),
        'Signature' => (string) $request->headers->get('Signature'),
        ...($request->headers->has('Content-Digest') ? ['Content-Digest' => (string) $request->headers->get('Content-Digest')] : []),
    ];
}

/**
 * The RFC 9421 B.2 test-request: `POST /foo?param=Value&Pet=dog` to
 * example.com with `{"hello": "world"}`.
 */
function rfc9421TestRequest(): Request
{
    return Request::create('http://example.com/foo?param=Value&Pet=dog', 'POST', [], [], [], [
        'HTTP_HOST' => 'example.com',
        'HTTP_DATE' => 'Tue, 20 Apr 2021 02:07:55 GMT',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_CONTENT_DIGEST' => 'sha-512=:WZDPaVn/7XgHaAy8pmojAkGWoRx2UFChF41A2svX+TaPm+AbwAgBWnrIiYllu7BNNyealdVLvRwEmTHWXvJwew==:',
        'CONTENT_LENGTH' => '18',
    ], '{"hello": "world"}');
}

/**
 * The parsed Inner List of one `Signature-Input` member.
 */
function signatureInputParams(string $signatureInput, string $label): InnerList
{
    $member = StructuredFields::parseDictionary($signatureInput)[$label] ?? null;

    return $member instanceof InnerList ? $member : throw new RuntimeException("No inner list labelled {$label}.");
}
