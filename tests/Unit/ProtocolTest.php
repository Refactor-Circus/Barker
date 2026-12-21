<?php

declare(strict_types=1);

use RefactorCircus\Barker\Data\Envelope;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Data\Messages;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;

it('builds the published URLs from the version', function () {
    expect(Protocol::VERSION)->toBe('2026-08-25')
        ->and(Protocol::specUrl('shopping/catalog/search'))->toBe('https://ucp.dev/2026-08-25/specification/shopping/catalog/search')
        ->and(Protocol::schemaUrl('shopping/catalog_search.json'))->toBe('https://ucp.dev/2026-08-25/schemas/shopping/catalog_search.json')
        ->and(Protocol::serviceSchemaUrl('common', 'mcp.openrpc.json'))->toBe('https://ucp.dev/2026-08-25/services/common/mcp.openrpc.json')
        ->and(Protocol::specUrl())->toBe('https://ucp.dev/2026-08-25/specification');
});

it('maps each protocol error to its REST status and JSON-RPC code', function (Closure $make, string $code, int $status, int $rpc) {
    $error = $make();

    expect($error->ucpCode)->toBe($code)
        ->and($error->status)->toBe($status)
        ->and($error->rpcCode)->toBe($rpc)
        ->and($error->content())->not->toBe('')
        ->and($error->content())->not->toStartWith('barker::');
})->with([
    [fn () => ProtocolErrorException::invalidProfileUrl(), 'invalid_profile_url', 400, -32001],
    [fn () => ProtocolErrorException::profileUnreachable(), 'profile_unreachable', 424, -32001],
    [fn () => ProtocolErrorException::profileMalformed(), 'profile_malformed', 422, -32001],
    [fn () => ProtocolErrorException::versionUnsupported(), 'version_unsupported', 422, -32001],
    [fn () => ProtocolErrorException::profileNotTrusted(), 'profile_not_trusted', 403, -32000],
    [fn () => ProtocolErrorException::signatureMissing(), 'signature_missing', 401, -32000],
    [fn () => ProtocolErrorException::signatureInvalid(), 'signature_invalid', 401, -32000],
    [fn () => ProtocolErrorException::keyNotFound(), 'key_not_found', 401, -32000],
    [fn () => ProtocolErrorException::digestMismatch(), 'digest_mismatch', 400, -32600],
    [fn () => ProtocolErrorException::algorithmUnsupported(), 'algorithm_unsupported', 400, -32600],
    [fn () => ProtocolErrorException::invalidRequest(), 'invalid_request', 400, -32602],
    [fn () => ProtocolErrorException::requestTooLarge(), 'request_too_large', 400, -32602],
    [fn () => ProtocolErrorException::invalidCursor(), 'invalid_cursor', 400, -32602],
    [fn () => ProtocolErrorException::unsupportedMediaType(), 'unsupported_media_type', 415, -32600],
    [fn () => ProtocolErrorException::rateLimited(12), 'rate_limited', 429, -32000],
    [fn () => ProtocolErrorException::unavailable('pricing_unavailable', 30), 'pricing_unavailable', 503, -32000],
    [fn () => ProtocolErrorException::identityRequired(), 'identity_required', 401, -32000],
    [fn () => ProtocolErrorException::insufficientScope(), 'insufficient_scope', 403, -32000],
    [fn () => ProtocolErrorException::internal(), 'internal_error', 500, -32603],
]);

it('names the supported version when the platform version is not it', function () {
    expect(ProtocolErrorException::versionUnsupported()->content())->toContain(Protocol::VERSION);
});

it('gives validation and throttling errors a recoverable severity, identity a buyer review', function () {
    expect(ProtocolErrorException::invalidRequest()->severity)->toBe('recoverable')
        ->and(ProtocolErrorException::rateLimited(5)->severity)->toBe('recoverable')
        ->and(ProtocolErrorException::identityRequired()->severity)->toBe('requires_buyer_review')
        ->and(ProtocolErrorException::signatureInvalid()->severity)->toBe('unrecoverable');
});

it('carries Retry-After, extra headers and the MCP error data', function () {
    $error = ProtocolErrorException::unavailable('pricing_unavailable', 30, 'Prices are down.')
        ->withContinueUrl('https://shop.test/catalog')
        ->withHeaders(['X-Extra' => 'yes']);

    expect($error->responseHeaders())->toBe(['X-Extra' => 'yes', 'Retry-After' => '30'])
        ->and($error->rpcData())->toBe([
            'code' => 'pricing_unavailable',
            'content' => 'Prices are down.',
            'continue_url' => 'https://shop.test/catalog',
            'retry_after' => 30,
        ]);
});

it('carries a WWW-Authenticate challenge', function () {
    $error = ProtocolErrorException::identityRequired(['WWW-Authenticate' => 'Bearer realm="https://shop.test"']);

    expect($error->responseHeaders())->toBe(['WWW-Authenticate' => 'Bearer realm="https://shop.test"'])
        ->and($error->rpcData())->toBe(['code' => 'identity_required', 'content' => $error->content()]);
});

it('builds the error envelope from an exception', function () {
    $body = Envelope::fromException(ProtocolErrorException::invalidRequest('Bad query.', '$.query')->withContinueUrl('https://shop.test'));

    expect($body)->toBe([
        'ucp' => ['version' => Protocol::VERSION, 'status' => 'error'],
        'messages' => [['type' => 'error', 'code' => 'invalid_request', 'content' => 'Bad query.', 'severity' => 'recoverable', 'path' => '$.query']],
        'continue_url' => 'https://shop.test',
    ])->and($body)->toMatchUcpSchema('common/types/error_response.json');
});

it('builds the error envelope from messages, with extra ucp members', function () {
    $messages = (new Messages)
        ->add(Message::error('capabilities_incompatible', 'No common catalog capability.'))
        ->add(Message::info('More detail.', 'note'));

    $body = Envelope::fromMessages($messages, 'https://shop.test', ['capabilities' => new stdClass]);

    expect(json_encode($body))->toContain('"capabilities":{}')
        ->and($body)->toMatchUcpSchema('common/types/error_response.json')
        ->and($messages->hasErrors())->toBeTrue()
        ->and($messages)->toHaveCount(2);
});

it('renders the envelope wherever the exception surfaces', function () {
    $response = ProtocolErrorException::rateLimited(7)->render();

    expect($response->getStatusCode())->toBe(429)
        ->and($response->headers->get('Retry-After'))->toBe('7')
        ->and($response->getData(true)['messages'][0]['code'])->toBe('rate_limited');
});

it('reports only server errors', function () {
    expect(ProtocolErrorException::signatureInvalid()->report())->toBeTrue()
        ->and(ProtocolErrorException::internal()->report())->toBeFalse();
});

it('serialises messages without empty members', function () {
    expect(Message::warning('filter_ignored', 'Ignored.', '$.filters.price', 'disclosure', 'https://shop.test/p', 'plain')->toArray())->toBe([
        'type' => 'warning',
        'code' => 'filter_ignored',
        'content' => 'Ignored.',
        'path' => '$.filters.price',
        'presentation' => 'disclosure',
        'url' => 'https://shop.test/p',
        'content_type' => 'plain',
    ])->and(Message::info('Hi.')->toArray())->toBe(['type' => 'info', 'content' => 'Hi.']);
});
