<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Protocol HTTP helpers
|--------------------------------------------------------------------------
|
| Throwaway routes behind Barker's middleware, and REST calls that send
| what the protocol requires (`Request-Id`, a JSON body).
|
*/

/**
 * Mount a POST route at `$uri` behind the given middleware, answering
 * with what `$action` returns (or throws).
 *
 * @param  list<string>  $middleware
 */
function protocolRoute(string $uri, Closure $action, array $middleware = ['barker.http'], string $method = 'post'): void
{
    Route::match([$method], $uri, $action)->middleware($middleware);
}

/**
 * POST JSON to a protocol route with a `Request-Id`; headers given win.
 *
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function protocolPost(string $uri, array $body = [], array $headers = []): TestResponse
{
    return test()->postJson($uri, $body, [...['Request-Id' => 'req-test-1'], ...$headers]);
}
