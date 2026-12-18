<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Signing\Contracts\Signer;
use RefactorCircus\Barker\Domains\Signing\Contracts\Verifier;
use RefactorCircus\Barker\Domains\Signing\Support\ContentDigest;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    config()->set('barker.signing.keys', [['pem' => testSigningKeyPem(), 'status' => 'active']]);
});

it('signs a 201 JSON response that its own verifier accepts', function (): void {
    $this->travelTo(now()->setTimestamp(1_766_000_000));
    $jwk = publicJwkFor(testSigningKeyPem());
    $response = new JsonResponse(['id' => 'prod_1', 'title' => 'Boots'], 201);

    app(Signer::class)->signResponse($response);

    expect($response->headers->get('Content-Digest'))->toBe(ContentDigest::create((string) $response->getContent()))
        ->and($response->headers->get('Signature-Input'))->toBe('sig1=("@status" "content-digest" "content-type");created=1766000000;keyid="'.$jwk['kid'].'"')
        ->and($response->headers->get('Signature'))->toMatch('/^sig1=:[A-Za-z0-9+\/]+=*:$/');

    $result = app(Verifier::class)->verifyResponse($response, [$jwk]);

    expect($result->verified)->toBeTrue()
        ->and($result->keyId)->toBe($jwk['kid']);

    $response->setStatusCode(200);

    expect(app(Verifier::class)->verifyResponse($response, [$jwk])->code)->toBe('signature_invalid');
});

it('signs only the status of a response without a body', function (): void {
    $response = new Response('', 204);

    app(Signer::class)->signResponse($response);

    expect($response->headers->has('Content-Digest'))->toBeFalse()
        ->and($response->headers->get('Signature-Input'))->toStartWith('sig1=("@status");created=')
        ->and(app(Verifier::class)->verifyResponse($response, [publicJwkFor(testSigningKeyPem())])->verified)->toBeTrue();
});

it('leaves the response alone without an active key', function (): void {
    config()->set('barker.signing.keys', []);
    $response = new JsonResponse(['ok' => true]);

    app(Signer::class)->signResponse($response);

    expect($response->headers->has('Signature'))->toBeFalse()
        ->and($response->headers->has('Content-Digest'))->toBeFalse();
});

it('signs a request with the active key under UCP coverage', function (): void {
    $request = Request::create('https://shop.test/ucp/catalog/lookup?x=1', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_UCP_AGENT' => 'profile="https://platform.example/.well-known/ucp"',
        'HTTP_IDEMPOTENCY_KEY' => 'idem-1',
    ], '{"ids":["prod_1"]}');

    app(Signer::class)->signRequest($request);

    expect($request->headers->get('Signature-Input'))->toStartWith('sig1=("@method" "@authority" "@path" "@query" "ucp-agent" "idempotency-key" "content-digest" "content-type");created=')
        ->and(app(Verifier::class)->verify($request, [publicJwkFor(testSigningKeyPem())])->verified)->toBeTrue();
});

it('needs an active key to sign a request', function (): void {
    config()->set('barker.signing.keys', []);

    app(Signer::class)->signRequest(Request::create('https://shop.test/x'));
})->throws(InvalidSigningKeyException::class);

it('builds headers for the test client that verify on the request it sends', function (): void {
    $headers = signedTestHeaders('POST', 'https://shop.test/ucp/catalog/search', '{"query":"boots"}', [
        'Content-Type' => 'application/json',
        'UCP-Agent' => 'profile="https://platform.example/.well-known/ucp"',
    ], testSigningKeyPem('ed25519'));

    $server = [];

    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
    }

    $request = Request::create('https://shop.test/ucp/catalog/search', 'POST', [], [], [], $server, '{"query":"boots"}');

    expect($headers)->toHaveKeys(['Content-Digest', 'Signature-Input', 'Signature', 'UCP-Agent'])
        ->and(app(Verifier::class)->verify($request, [publicJwkFor(testSigningKeyPem('ed25519'))])->verified)->toBeTrue();
});
