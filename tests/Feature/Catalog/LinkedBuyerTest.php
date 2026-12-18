<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Domains\Identity\Support\ScopePolicy;

/*
 * AC 33 over REST: a request is personalised only for a valid token whose
 * scopes satisfy identity.personalization.scopes and whose user the
 * BuyerResolver maps to an account. A personalised answer carries the
 * provider's price on the account basis; any other answers public prices.
 */

beforeEach(function () {
    fakeCatalog()->product('boots', title: 'Boots', price: 12000);
    fakePrices(['boots-v1' => 9000]);
});

it('personalises only a linked buyer', function (string $policy, ?array $scopes, bool $buyer, bool $linked) {
    config(['barker.identity.personalization.scopes' => $policy]);
    fakeBuyer($buyer ? 'ACME-1' : null);
    $headers = $scopes === null ? [] : ['Authorization' => 'Bearer '.issueTestToken($scopes, testUser())];

    $response = catalogPost('catalog/search', ['query' => 'boots'], $headers);
    expectCatalogSchema($response, 'catalog/search');

    $response->assertOk()->assertJsonPath('products.0.variants.0.price.amount', $linked ? 9000 : 12000);
    expect($response->json('products.0.variants.0.metadata')['test.shop.pricing']['basis'])->toBe($linked ? 'account' : 'public')
        ->and(str_contains((string) $response->headers->get('Cache-Control'), 'no-store'))->toBe($linked);
})->with(function (): iterable {
    $search = UcpScope::CatalogSearch->value;
    $lookup = UcpScope::CatalogLookup->value;

    foreach ([true, false] as $buyer) {
        $who = $buyer ? 'with an account' : 'without an account';

        yield "no token, {$who}" => [ScopePolicy::ANY_UCP, null, $buyer, false];

        foreach ([
            ScopePolicy::ANY_UCP => ['operation scope' => [[$search], true], 'other UCP scope' => [[$lookup], true], 'no UCP scope' => [['openid'], false]],
            ScopePolicy::OPERATION => ['operation scope' => [[$search], true], 'other UCP scope' => [[$lookup], false], 'no UCP scope' => [['openid'], false]],
            ScopePolicy::NONE => ['operation scope' => [[$search], true], 'other UCP scope' => [[$lookup], true], 'no UCP scope' => [['openid'], true]],
        ] as $policy => $cases) {
            foreach ($cases as $case => [$scopes, $holds]) {
                yield "{$policy}, {$case}, {$who}" => [$policy, $scopes, $buyer, $holds && $buyer];
            }
        }
    }
});

it('refuses a token for another audience with 401 identity_required', function () {
    fakeBuyer();

    $response = catalogPost('catalog/search', ['query' => 'boots'], [
        'Authorization' => 'Bearer '.issueTestToken(UcpScope::values(), testUser(), 'https://elsewhere.test'),
    ]);
    expectCatalogSchema($response, 'catalog/search');

    $response->assertStatus(401)->assertJsonPath('messages.0.code', 'identity_required');
    expect($response->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"');
});

it('asks the buyer resolver for no account when there is no token', function () {
    $resolver = fakeBuyer();

    catalogPost('catalog/lookup', ['ids' => ['boots']])->assertOk();

    expect($resolver->calls)->toBe(0);
});

it('gates an operation listed in identity_linking.scopes before reading the catalog', function () {
    config(['barker.identity_linking.scopes' => [UcpScope::CatalogLookup->value => []]]);

    $response = catalogPost('catalog/lookup', ['ids' => ['boots']]);
    expectCatalogSchema($response, 'catalog/lookup');

    $response->assertStatus(401)->assertJsonPath('messages.0.code', 'identity_required');
    expect(fakeCatalog()->resolves)->toBe([]);

    $scoped = catalogPost('catalog/lookup', ['ids' => ['boots']], ['Authorization' => 'Bearer '.issueTestToken([UcpScope::CatalogSearch->value], testUser())]);

    $scoped->assertStatus(403)->assertJsonPath('messages.0.code', 'insufficient_scope');
});

it('resolves the buyer once per request', function (string $path, array $body) {
    $buyers = fakeBuyer();

    catalogPost($path, $body, ['Authorization' => 'Bearer '.issueTestToken([UcpScope::CatalogSearch->value, UcpScope::CatalogLookup->value], testUser())])->assertOk();

    expect($buyers->calls)->toBe(1);
})->with([
    'search' => ['catalog/search', ['query' => 'boots']],
    'lookup' => ['catalog/lookup', ['ids' => ['boots']]],
    'product' => ['catalog/product', ['id' => 'boots']],
]);
