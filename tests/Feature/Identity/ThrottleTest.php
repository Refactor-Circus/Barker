<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use RefactorCircus\Barker\Domains\Identity\Enums\UcpScope;

beforeEach(function () {
    $this->freezeTime();
    config(['barker.limits.per_minute' => 2]);
    protocolRoute('/ucp/throttle-test', fn () => ['ok' => true], ['barker.http', 'barker.identity', 'barker.throttle']);
});

/**
 * @param  array<string, string>  $headers
 */
function throttled(array $headers = [], string $ip = '203.0.113.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/ucp/throttle-test', [], [...['Request-Id' => 'req-throttle'], ...$headers]);
}

it('announces the policy and what is left on every response', function () {
    throttled()
        ->assertOk()
        ->assertHeader('RateLimit-Policy', '"barker";q=2;w=60')
        ->assertHeader('RateLimit', '"barker";r=1;t=60');

    throttled()->assertOk()->assertHeader('RateLimit', '"barker";r=0;t=60');
});

it('answers 429 rate_limited in the envelope with Retry-After past the limit', function () {
    throttled();
    throttled();

    $response = throttled()
        ->assertStatus(429)
        ->assertHeader('Retry-After', '60')
        ->assertHeader('Request-Id', 'req-throttle')
        ->assertHeader('RateLimit-Policy', '"barker";q=2;w=60')
        ->assertHeader('RateLimit', '"barker";r=0;t=60')
        ->assertJsonPath('messages.0.code', 'rate_limited')
        ->assertJsonPath('messages.0.severity', 'recoverable');

    expect($response)->toMatchUcpSchema('common/types/error_response.json');
});

it('counts each IP apart when nothing else names the caller', function () {
    throttled(ip: '203.0.113.1');
    throttled(ip: '203.0.113.1');

    throttled(ip: '203.0.113.1')->assertStatus(429);
    throttled(ip: '203.0.113.2')->assertOk();
});

it('counts a platform profile host across IPs', function () {
    $agent = ['UCP-Agent' => 'profile="https://Platform.example/.well-known/ucp"'];

    throttled($agent, '203.0.113.1');
    throttled(['UCP-Agent' => 'profile="https://platform.example/other"'], '203.0.113.2');

    throttled($agent, '203.0.113.3')->assertStatus(429);
    throttled(['UCP-Agent' => 'profile="https://other.example/.well-known/ucp"'], '203.0.113.3')->assertOk();
});

it('falls back to the IP for a malformed UCP-Agent', function () {
    throttled(['UCP-Agent' => 'profile=<<not a dictionary'], '203.0.113.1');
    throttled(['UCP-Agent' => 'profile=<<not a dictionary'], '203.0.113.1');

    throttled(['UCP-Agent' => 'profile=<<not a dictionary'], '203.0.113.1')->assertStatus(429);
    throttled(['UCP-Agent' => 'profile=<<not a dictionary'], '203.0.113.9')->assertOk();
});

it('counts a token\'s OAuth client before its user, profile or IP', function () {
    $user = testUser();
    $other = testUser();

    throttled(['Authorization' => 'Bearer '.issueTestToken([UcpScope::CatalogSearch->value], $user)], '203.0.113.1');
    throttled(['Authorization' => 'Bearer '.issueTestToken([], $other)], '203.0.113.2');

    throttled(['Authorization' => 'Bearer '.issueTestToken([], $other)], '203.0.113.3')->assertStatus(429);
    throttled(['Authorization' => 'Bearer '.issueTestToken([], $other, clientId: 'another-client')], '203.0.113.3')->assertOk();
});

it('counts a user when the token names no client', function () {
    $user = testUser();

    throttled(['Authorization' => 'Bearer '.issueTestToken([], $user, clientId: null)], '203.0.113.1');
    throttled(['Authorization' => 'Bearer '.issueTestToken([], $user, clientId: null)], '203.0.113.2');

    throttled(['Authorization' => 'Bearer '.issueTestToken([], $user, clientId: null)], '203.0.113.3')->assertStatus(429);
    throttled(['Authorization' => 'Bearer '.issueTestToken([], testUser(), clientId: null)], '203.0.113.3')->assertOk();
});
