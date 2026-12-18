<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;

it('names the two catalog scopes', function () {
    expect(UcpScope::CatalogSearch->value)->toBe('dev.ucp.shopping.catalog.search:read')
        ->and(UcpScope::CatalogLookup->value)->toBe('dev.ucp.shopping.catalog.lookup:read')
        ->and(UcpScope::values())->toBe(['dev.ucp.shopping.catalog.search:read', 'dev.ucp.shopping.catalog.lookup:read']);
});

it('matches the identity-linking scope-token pattern', function (UcpScope $scope) {
    $schema = json_decode((string) file_get_contents(UCP_FIXTURES.'/schemas/common/identity_linking.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($scope->value)->toMatch('/'.$schema['$defs']['scope_token']['pattern'].'/');
})->with(UcpScope::cases());

it('describes each scope in words', function (UcpScope $scope) {
    expect($scope->description())->toBeString()->not->toBe($scope->value)->not->toContain('barker::');
})->with(UcpScope::cases());
