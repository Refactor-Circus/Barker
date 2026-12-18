<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use RefactorCircus\Barker\Domains\Catalog\Data\ResolvedInput;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use Workbench\App\Conformance\ConformanceCatalog;
use Workbench\App\Conformance\ConformanceProfileFetcher;
use Workbench\App\Providers\WorkbenchServiceProvider;

/*
 * The workbench pieces bin/conformance serves the official suite with.
 */

function conformanceCatalog(): ConformanceCatalog
{
    return new ConformanceCatalog(dirname(__DIR__, 2).'/workbench/conformance/catalog.json');
}

it('searches the conformance catalog by title or description, page by page', function () {
    $first = conformanceCatalog()->search(new SearchCatalogData(query: 'flower'), 1, 2);
    $last = conformanceCatalog()->search(new SearchCatalogData(query: 'flower'), 2, 2);

    expect(array_map(fn ($item): string => $item->id, $first->items))->toBe(['prod_roses', 'prod_tulips'])
        ->and($first->hasMore)->toBeTrue()
        ->and(array_map(fn ($item): string => $item->id, $last->items))->toBe(['prod_lilies', 'prod_sunflowers'])
        ->and($last->hasMore)->toBeFalse();
});

it('resolves products, variants and SKUs in the conformance catalog', function () {
    $resolved = conformanceCatalog()->resolve(['prod_roses', 'var_roses_24', 'TULIPS-PL', 'nope']);

    expect($resolved['prod_roses']?->match)->toBe(ResolvedInput::FEATURED)
        ->and($resolved['var_roses_24']?->variantId)->toBe('var_roses_24')
        ->and($resolved['TULIPS-PL']?->variantId)->toBe('var_tulips_pink_large')
        ->and($resolved['nope'])->toBeNull();
});

it('reads the suite\'s agent profile from its local mock server, and nothing else', function () {
    Http::fake([
        'http://127.0.0.1:8285/profiles/agent.json' => Http::response(['ucp' => ['version' => '2026-08-25', 'services' => [], 'capabilities' => ['dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']]], 'payment_handlers' => []]]),
    ]);
    $fetcher = new ConformanceProfileFetcher(WorkbenchServiceProvider::CONFORMANCE_AGENT_HOST, WorkbenchServiceProvider::CONFORMANCE_AGENT_ORIGIN);

    $profile = $fetcher->fetch('https://conformance-agent.test/profiles/agent.json');

    expect($profile->version)->toBe('2026-08-25')
        ->and($profile->capabilities)->toHaveKey('dev.ucp.shopping.catalog.search')
        ->and(fn () => $fetcher->fetch('https://platform.example/profile.json'))->toThrow(ProtocolErrorException::class);
});
