<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Signing\Data\VerificationResult;
use RefactorCircus\Barker\Domains\Signing\Support\HttpMessageVerifier;
use RefactorCircus\Barker\Domains\Signing\Support\SignatureBase;
use Symfony\Component\HttpFoundation\Response;

/**
 * test-key-ecc-p256 (RFC 9421 B.1.3), public half.
 *
 * @return array<string, string>
 */
function signingRfcEccKey(): array
{
    return [
        'kty' => 'EC',
        'crv' => 'P-256',
        'kid' => 'test-key-ecc-p256',
        'x' => 'qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA',
        'y' => 'Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0',
    ];
}

/**
 * A request to sign: a JSON POST with a query and a UCP-Agent.
 */
function signingUcpRequest(string $body = '{"query":"boots"}'): Request
{
    return Request::create('https://shop.test/ucp/catalog/search?page=2', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_UCP_AGENT' => 'profile="https://platform.example/.well-known/ucp"',
    ], $body);
}

function signingVerifier(): HttpMessageVerifier
{
    return new HttpMessageVerifier;
}

it('verifies the RFC 9421 B.2.4 ECDSA response signature with the B.1.3 key', function (): void {
    $response = new Response('{"message": "good dog"}', 200, [
        'Date' => 'Tue, 20 Apr 2021 02:07:56 GMT',
        'Content-Type' => 'application/json',
        'Content-Digest' => 'sha-512=:mEWXIS7MaLRuGgxOBdODa3xqM1XdEvxoYhvlCFJ41QJgJc4GTsPp29l5oGX69wWdXymyU0rjJuahq4l5aGgfLQ==:',
        'Content-Length' => '23',
        'Signature-Input' => 'sig-b24=("@status" "content-type" "content-digest" "content-length");created=1618884473;keyid="test-key-ecc-p256"',
        'Signature' => 'sig-b24=:wNmSUAhwb5LxtOtOpNa6W5xj067m5hFrj0XQ4fvpaCLx0NKocgPquLgyahnzDnDAUy5eCdlYUEkLIj+32oiasw==:',
    ]);

    $result = signingVerifier()->verifyResponse($response, [signingRfcEccKey()]);

    expect($result->verified)->toBeTrue()
        ->and($result->keyId)->toBe('test-key-ecc-p256');

    $response->setContent('{"message": "bad dog"}');

    expect(signingVerifier()->verifyResponse($response, [signingRfcEccKey()])->code)->toBe('digest_mismatch');
});

it('verifies the RFC 9421 B.2.6 Ed25519 request signature with the B.1.4 key', function (): void {
    $request = rfc9421TestRequest();
    $input = 'sig-b26=("date" "@method" "@path" "@authority" "content-type" "content-length");created=1618884473;keyid="test-key-ed25519"';
    $params = signatureInputParams($input, 'sig-b26');
    $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'test-key-ed25519', 'x' => 'JrQLj5P_89iXES9-vFgrIy29clF9CC_oPPsw3c5D0bs'];
    $signature = (string) base64_decode('wqcAqbmYJ2ji2glfAMaRy4gruYYnx2nEFN2HN6jrnDnQCK1u02Gb04v9EDgwUPiu4A0w6vuQv5lIp5WPpBKRCw==');

    $base = SignatureBase::forRequest($request, $params);

    expect(signingVerifier()->verifySignature($base, $signature, $jwk))->toBeTrue()
        ->and(signingVerifier()->verifySignature($base.' ', $signature, $jwk))->toBeFalse();

    // Under UCP's rules the same signature is skipped: it covers neither
    // the query nor the body's digest.
    $request->headers->set('Signature-Input', $input);
    $request->headers->set('Signature', 'sig-b26=:'.base64_encode($signature).':');

    expect(signingVerifier()->verify($request, [$jwk])->code)->toBe('signature_invalid');
})->skip(! extension_loaded('sodium'), 'ext-sodium is not loaded');

it('verifies a request a platform signed', function (string $type): void {
    $request = signingUcpRequest();
    $jwk = publicJwkFor(testSigningKeyPem($type));
    signTestRequest($request, testSigningKeyPem($type), $jwk['kid']);

    $result = signingVerifier()->verify($request, [$jwk]);

    expect($result->verified)->toBeTrue()
        ->and($result->signed)->toBeTrue()
        ->and($result->keyId)->toBe($jwk['kid'])
        ->and($result->toException())->toBeNull();
})->with(['ec', 'ed25519']);

it('reports an unsigned request, or signature_missing when one is required', function (): void {
    $unsigned = signingVerifier()->verify(signingUcpRequest(), []);
    $required = signingVerifier()->verify(signingUcpRequest(), [], required: true);

    expect($unsigned->verified)->toBeFalse()
        ->and($unsigned->signed)->toBeFalse()
        ->and($unsigned->code)->toBeNull()
        ->and($required->code)->toBe('signature_missing')
        ->and($required->toException()?->status)->toBe(401);
});

it('answers digest_mismatch when the body does not match its Content-Digest', function (): void {
    $request = signingUcpRequest();
    $request->headers->set('Content-Digest', 'sha-256=:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=:');

    $result = signingVerifier()->verify($request, []);

    expect($result->code)->toBe('digest_mismatch')
        ->and($result->toException()?->rpcCode)->toBe(-32600);
});

it('checks the body it is given over the request content', function (): void {
    $request = signingUcpRequest();
    $jwk = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem(), $jwk['kid']);

    expect(signingVerifier()->verify($request, [$jwk], '{"query":"socks"}')->code)->toBe('digest_mismatch');
});

it('skips a signature over a digest of unknown algorithms only', function (): void {
    $request = signingUcpRequest();
    $request->headers->set('Content-Digest', 'unixsum=:GQU=:');
    $jwk = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem(), $jwk['kid']);

    expect(signingVerifier()->verify($request, [$jwk])->code)->toBe('signature_invalid');
});

it('fails a signature on its first problem', function (string $code, ?string $kid, ?array $components = null, array $parameters = [], string $pem = 'ec', ?array $jwks = null, bool $unknownKeyId = false): void {
    $request = signingUcpRequest();
    $own = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem($pem), $kid ?? $own['kid'], $components, $parameters);

    $result = signingVerifier()->verify($request, $jwks ?? [$own]);

    expect($result->verified)->toBeFalse()
        ->and($result->code)->toBe($code)
        ->and($result->unknownKeyId)->toBe($unknownKeyId);
})->with([
    'unknown keyid' => ['key_not_found', 'some-other-key', 'unknownKeyId' => true],
    'no keyid' => ['signature_invalid', null, 'parameters' => ['keyid' => true]],
    'rsa key' => ['algorithm_unsupported', 'rsa-1', 'jwks' => [['kid' => 'rsa-1', 'kty' => 'RSA', 'n' => 'abc', 'e' => 'AQAB']]],
    'p-384 key' => ['algorithm_unsupported', 'ec-384', 'jwks' => [['kid' => 'ec-384', 'kty' => 'EC', 'crv' => 'P-384', 'x' => 'abc', 'y' => 'abc']]],
    'tagged web-bot-auth' => ['signature_invalid', null, 'parameters' => ['tag' => 'web-bot-auth']],
    'other tag' => ['signature_invalid', null, 'parameters' => ['tag' => 'something']],
    'expired' => ['signature_invalid', null, 'parameters' => ['expires' => time() - 10]],
    'created too far ahead' => ['signature_invalid', null, 'parameters' => ['created' => time() + 3600]],
    'missing @query' => ['signature_invalid', null, ['@method', '@authority', '@path', 'ucp-agent', 'content-digest', 'content-type']],
    'missing ucp-agent' => ['signature_invalid', null, ['@method', '@authority', '@path', '@query', 'content-digest', 'content-type']],
    'missing content-digest' => ['signature_invalid', null, ['@method', '@authority', '@path', '@query', 'ucp-agent', 'content-type']],
    'missing content-type' => ['signature_invalid', null, ['@method', '@authority', '@path', '@query', 'ucp-agent', 'content-digest']],
    'signed by another key' => ['signature_invalid', null, 'pem' => 'ed25519'],
]);

it('does not let a key meant for encryption verify', function (): void {
    $request = signingUcpRequest();
    $jwk = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem(), $jwk['kid']);

    $result = signingVerifier()->verify($request, [[...$jwk, 'use' => 'enc']]);

    expect($result->code)->toBe('key_not_found')
        ->and($result->unknownKeyId)->toBeTrue();
});

it('requires the conditional headers when present', function (): void {
    $request = signingUcpRequest();
    $request->headers->set('Idempotency-Key', 'abc');
    $request->headers->set('Signature-Agent', '"https://platform.example"');

    expect(HttpMessageVerifier::requiredRequestComponents($request, true))->toBe([
        '@method', '@authority', '@path', '@query', 'ucp-agent', 'signature-agent', 'idempotency-key', 'content-digest', 'content-type',
    ])->and(HttpMessageVerifier::requiredRequestComponents(Request::create('https://shop.test/x'), false))->toBe(['@method', '@authority', '@path']);
});

it('accepts a signature that still has time left, within the skew', function (): void {
    $request = signingUcpRequest();
    $jwk = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem(), $jwk['kid'], parameters: ['created' => time() + 200, 'expires' => time() + 60]);

    expect(signingVerifier()->verify($request, [$jwk])->verified)->toBeTrue();
});

it('fails a tampered request', function (): void {
    $request = signingUcpRequest();
    $jwk = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem(), $jwk['kid']);
    $request->headers->set('UCP-Agent', 'profile="https://evil.example/.well-known/ucp"');

    expect(signingVerifier()->verify($request, [$jwk])->code)->toBe('signature_invalid');
});

it('passes when any one signature verifies, and otherwise reports the first failure', function (): void {
    $jwk = publicJwkFor(testSigningKeyPem());

    $passing = signingUcpRequest();
    signTestRequest($passing, testSigningKeyPem(), 'unknown-key');
    signTestRequest($passing, testSigningKeyPem(), $jwk['kid']);

    $failing = signingUcpRequest();
    signTestRequest($failing, testSigningKeyPem(), $jwk['kid'], parameters: ['tag' => 'web-bot-auth']);
    signTestRequest($failing, testSigningKeyPem(), 'unknown-key');

    $passed = signingVerifier()->verify($passing, [$jwk]);
    $failed = signingVerifier()->verify($failing, [$jwk]);

    expect($passing->headers->get('Signature-Input'))->toContain('sig1=')->toContain('sig2=')
        ->and($passed->verified)->toBeTrue()
        ->and($passed->keyId)->toBe($jwk['kid'])
        ->and($failed->code)->toBe('signature_invalid')
        ->and($failed->unknownKeyId)->toBeTrue();
});

it('fails malformed signature headers', function (array $headers): void {
    $request = signingUcpRequest();

    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    expect(signingVerifier()->verify($request, [signingRfcEccKey()])->code)->toBe('signature_invalid');
})->with([
    'unparseable' => [['Signature-Input' => 'sig1=(', 'Signature' => 'sig1=:AA==:']],
    'signature without input' => [['Signature' => 'sig1=:AA==:']],
    'input without signature' => [['Signature-Input' => 'sig1=("@method");keyid="test-key-ecc-p256"']],
    'input is not an inner list' => [['Signature-Input' => 'sig1="x"', 'Signature' => 'sig1=:AA==:']],
    'signature is not bytes' => [['Signature-Input' => 'sig1=("@method");keyid="test-key-ecc-p256"', 'Signature' => 'sig1="x"']],
]);

it('maps each failure code to its protocol error', function (string $code, int $status, int $rpcCode): void {
    $exception = VerificationResult::failed($code)->toException();

    expect($exception?->ucpCode)->toBe($code)
        ->and($exception?->status)->toBe($status)
        ->and($exception?->rpcCode)->toBe($rpcCode);
})->with([
    ['signature_missing', 401, -32000],
    ['signature_invalid', 401, -32000],
    ['key_not_found', 401, -32000],
    ['algorithm_unsupported', 400, -32600],
    ['digest_mismatch', 400, -32600],
]);

it('reads the allowed clock skew from signatures.max_skew', function (): void {
    config()->set('barker.signatures.max_skew', 60);
    $request = signingUcpRequest();
    $jwk = publicJwkFor(testSigningKeyPem());
    signTestRequest($request, testSigningKeyPem(), $jwk['kid'], parameters: ['created' => time() + 200]);

    expect(signingVerifier()->verify($request, [$jwk])->code)->toBe('signature_invalid');
});
