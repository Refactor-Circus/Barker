<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;
use RefactorCircus\Barker\Protocol;

/*
 * AC 60: every catalog and location case runs on REST and on MCP, and the
 * answers differ only in framing: a REST 200 body is the MCP result's
 * structuredContent, a REST error envelope the JSON-RPC error's data, with
 * the same HTTP status.
 */

beforeEach(function () {
    $this->freezeTime();

    fakeCatalog()
        ->product('boots', title: 'Boots', price: 12000, categories: ['footwear'])
        ->product('socks', title: 'Socks', price: 900)
        ->product('tee', title: 'Tee', variants: [
            ['id' => 'tee-blue', 'price' => 2500, 'options' => ['Color' => 'Blue']],
            ['id' => 'tee-red', 'price' => 2600, 'options' => ['Color' => 'Red']],
        ], options: ['Color' => ['Blue', 'Red']]);

    config(['barker.locations.list' => [
        ['id' => 'loc_a', 'name' => 'Store A', 'geo' => ['latitude' => 40.7, 'longitude' => -74.01], 'amenities' => ['dev.ucp.amenity.parking' => ['description' => 'Parking']]],
        ['id' => 'loc_b', 'name' => 'Store B', 'geo' => ['latitude' => 34.05, 'longitude' => -118.25]],
        ['id' => 'loc_c', 'name' => 'Kiosk C'],
    ]]);
});

it('answers the same on REST and MCP', function (string $tool, array $input, ?Closure $arrange, ?Closure $headers) {
    $arrange?->__invoke();

    $rest = mcpRestCall($tool, $input, $headers === null ? [] : $headers('rest'));
    $mcp = mcpCall($tool, $input, $headers === null ? [] : $headers('mcp'));

    expectMcpParity($rest, $mcp, $tool);
})->with([
    // Catalog search
    'search by query' => ['search_catalog', ['query' => 'boots'], null, null],
    'search a page with a cursor' => ['search_catalog', ['query' => 'o', 'pagination' => ['limit' => 1]], null, null],
    'search by category' => ['search_catalog', ['filters' => ['categories' => ['footwear']]], null, null],
    'search by price' => ['search_catalog', ['query' => 'o', 'filters' => ['price' => ['max' => 1000]], 'context' => ['currency' => 'USD']], null, null],
    'search without input' => ['search_catalog', [], null, null],
    'search with a bad limit' => ['search_catalog', ['query' => 'boots', 'pagination' => ['limit' => 'many']], null, null],
    'search with a bad cursor' => ['search_catalog', ['query' => 'boots', 'pagination' => ['cursor' => 'nope']], null, null],
    'search as a linked buyer' => ['search_catalog', ['query' => 'boots'], fn () => fakePrices(['boots-v1' => 9000]), fn (string $transport): array => $transport === 'mcp' ? mcpBuyerHeaders() : catalogBuyerHeaders()],
    'search with pricing down' => ['search_catalog', ['query' => 'boots'], fn () => fakePrices()->failWith(new PricingUnavailableException('down')), fn (string $transport): array => $transport === 'mcp' ? mcpBuyerHeaders() : catalogBuyerHeaders()],
    'search behind a gate' => ['search_catalog', ['query' => 'boots'], fn () => config(['barker.identity_linking.scopes' => [UcpScope::CatalogSearch->value => []]]), null],
    'search without the capability' => ['search_catalog', ['query' => 'boots'], fn () => fakePlatform(['dev.ucp.shopping.catalog.lookup' => [['version' => Protocol::VERSION]]]), null],

    // Catalog lookup
    'lookup ids' => ['lookup_catalog', ['ids' => ['boots', 'tee-red', 'nope']], null, null],
    'lookup without ids' => ['lookup_catalog', ['ids' => []], null, null],
    'lookup past the cap' => ['lookup_catalog', ['ids' => array_map(fn (int $i): string => 'id-'.$i, range(1, 11))], null, null],

    // Product
    'product with a selection' => ['get_product', ['id' => 'tee', 'selected' => [['name' => 'Color', 'label' => 'Red']]], null, null],
    'product by variant' => ['get_product', ['id' => 'tee-blue'], null, null],
    'unknown product' => ['get_product', ['id' => 'nope'], null, null],
    'product with a bad selection' => ['get_product', ['id' => 'tee', 'selected' => 'Red'], null, null],

    // Locations
    'browse locations' => ['search_locations', [], null, null],
    'search locations by query' => ['search_locations', ['query' => 'store'], null, null],
    'search locations by distance' => ['search_locations', ['distance' => ['center' => ['latitude' => 40.7, 'longitude' => -74.0], 'max' => 5000]], null, null],
    'search locations by amenity' => ['search_locations', ['filters' => ['amenities' => ['dev.ucp.amenity.parking']]], null, null],
    'search locations with a page' => ['search_locations', ['pagination' => ['limit' => 1]], null, null],
    'search locations with an unsupported filter' => ['search_locations', ['filters' => ['rating' => 5]], null, null],
    'lookup locations' => ['lookup_locations', ['ids' => ['loc_c', 'loc_a', 'nope']], null, null],
    'lookup locations without ids' => ['lookup_locations', [], null, null],
    'lookup locations past the cap' => ['lookup_locations', ['ids' => ['loc_a', 'loc_b', 'loc_c']], fn () => config(['barker.limits.location_ids' => 2]), null],
]);
