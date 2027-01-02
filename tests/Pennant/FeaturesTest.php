<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use RefactorCircus\Barker\Domains\Discovery\Support\Surfaces;
use RefactorCircus\Keystone\Packages\PackageRegistry;
use Workbench\App\Models\User;

it('defines a flag for each of its features', function (): void {
    expect(Feature::defined())->toContain(
        'barker.api',
        'barker.mcp',
        'barker.discovery',
        'barker.catalog',
        'barker.locations',
        'barker.identity-linking',
        'barker.price-disclosure',
        'barker.pricing',
        'barker.quantity-pricing',
        'barker.inventory',
        'barker.configuration',
    );
});

it('answers 404 before its own middleware while a flag is off', function (string $flag, string $method, string $uri): void {
    Http::fake();

    // Without the headers the protocol requires, its middleware would answer 400.
    expect($this->json($method, $uri, [], ['UCP-Agent' => 'profile="https://agent.example/profile.json"'])->status())->not->toBe(404);
    Http::assertNothingSent();

    Feature::for(null)->deactivate($flag);

    $response = $this->json($method, $uri, [], ['UCP-Agent' => 'profile="https://agent.example/profile.json"', 'Request-Id' => 'req-1']);

    $response->assertNotFound();
    Http::assertNothingSent();
})->with([
    ['barker.api', 'POST', '/ucp/catalog/search'],
    ['barker.catalog', 'POST', '/ucp/catalog/product'],
    ['barker.api', 'POST', '/ucp/locations/search'],
    ['barker.locations', 'POST', '/ucp/locations/lookup'],
    ['barker.mcp', 'POST', '/ucp/mcp'],
    ['barker.mcp', 'GET', '/ucp/mcp'],
    ['barker.mcp', 'DELETE', '/ucp/mcp'],
    ['barker.discovery', 'GET', '/.well-known/ucp'],
]);

it('stops advertising a surface whose flag is off', function (): void {
    expect(app(Surfaces::class)->catalog())->toBeTrue();

    Feature::for(null)->deactivate(['barker.catalog', 'barker.mcp', 'barker.identity-linking']);

    $profile = $this->get('/.well-known/ucp')->assertOk();

    expect($profile->json('ucp.services')['dev.ucp.shopping'])->toHaveCount(1)
        ->and(array_keys((array) $profile->json('ucp.capabilities')))->toBe([]);
});

it('takes one value for every caller', function (): void {
    $user = (new User)->forceFill(['id' => 1]);

    Feature::for($user)->activate('barker.inventory');
    $this->actingAs($user);

    expect(app(PackageRegistry::class)->get('barker')->active('inventory'))->toBeFalse();

    Feature::for(null)->activate('barker.inventory');

    expect(app(PackageRegistry::class)->get('barker')->active('inventory'))->toBeTrue();
});
