<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use RefactorCircus\Barker\Protocol;

$envelope = fn (): array => [
    'ucp' => ['version' => Protocol::VERSION, 'status' => 'error'],
    'messages' => [['type' => 'error', 'code' => 'not_found', 'content' => 'Nothing here.', 'severity' => 'unrecoverable']],
];

it('accepts a valid error envelope', function () use ($envelope) {
    expect($envelope())->toMatchUcpSchema('common/types/error_response.json');
});

it('rejects an invalid error envelope with readable errors', function () use ($envelope) {
    $bad = $envelope();
    $bad['messages'][0]['severity'] = 'catastrophic';
    $bad['extra'] = true;

    expect(ucpSchemaErrors($bad, 'common/types/error_response.json'))->not->toBeEmpty()
        ->and(fn () => expect($bad)->toMatchUcpSchema('common/types/error_response.json'))
        ->toThrow(ExpectationFailedException::class, 'does not match the UCP schema');
});

it('resolves fragment refs and service-document refs to the same schema', function () {
    expect(ucpSchemaUri('../../schemas/shopping/catalog_search.json#/$defs/search_response'))
        ->toBe('https://ucp.dev/schemas/shopping/catalog_search.json#/$defs/search_response')
        ->and(ucpSchema('shopping/catalog_search.json#/$defs/search_response'))
        ->toBe(ucpSchema('https://ucp.dev/schemas/shopping/catalog_search.json#/$defs/search_response'));
});

it('validates against a $defs fragment across files', function () {
    $response = [
        'ucp' => ['version' => Protocol::VERSION, 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => Protocol::VERSION]]]],
        'products' => [],
    ];

    expect($response)->toMatchUcpSchema('shopping/catalog_search.json#/$defs/search_response')
        ->and(ucpSchemaErrors(['products' => []], 'shopping/catalog_search.json#/$defs/search_response'))->not->toBeEmpty();
});

it('validates an inline schema whose refs point at the schemas folder', function () use ($envelope) {
    $schema = ['$ref' => '../../schemas/common/types/error_response.json'];

    expect($envelope())->toMatchUcpSchema($schema)
        ->and(ucpSchemaErrors(['ucp' => []], $schema))->not->toBeEmpty();
});

it('keeps JSON objects apart from arrays', function () {
    $profile = '{"ucp":{"version":"'.Protocol::VERSION.'","services":{},"payment_handlers":{}}}';

    expect($profile)->toMatchUcpSchema('profile.json#/$defs/business_schema');
});
