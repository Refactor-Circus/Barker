<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

const ENVELOPE = 'common/types/error_response.json';

beforeEach(function () {
    protocolRoute('/ucp-test/echo', fn (Request $request) => ['received' => $request->json()->all()]);
    protocolRoute('/ucp-test/mcp', fn () => ['jsonrpc' => '2.0'], ['barker.http:mcp']);
});

it('passes a well-formed request through and echoes Request-Id', function () {
    protocolPost('/ucp-test/echo', ['query' => 'boots'], ['Request-Id' => 'abc-123'])
        ->assertOk()
        ->assertHeader('Request-Id', 'abc-123')
        ->assertExactJson(['received' => ['query' => 'boots']]);
});

it('forces JSON even when the client asks for HTML', function () {
    protocolRoute('/ucp-test/fail', fn () => throw new RuntimeException('boom'));

    $this->post('/ucp-test/fail', [], ['Request-Id' => 'r1', 'Accept' => 'text/html'])
        ->assertStatus(500)
        ->assertHeader('Content-Type', 'application/json');
});

it('refuses a REST request without Request-Id', function (array $headers) {
    $response = $this->postJson('/ucp-test/echo', ['query' => 'boots'], $headers)
        ->assertStatus(400)
        ->assertJsonPath('messages.0.code', 'invalid_request')
        ->assertJsonPath('messages.0.severity', 'recoverable')
        ->assertJsonPath('messages.0.path', "$.headers['Request-Id']")
        ->assertJsonPath('ucp', ['version' => Protocol::VERSION, 'status' => 'error']);

    expect($response)->toMatchUcpSchema(ENVELOPE);
})->with([
    'absent' => [[]],
    'blank' => [['Request-Id' => '  ']],
]);

it('accepts a request without Request-Id when it is not required', function () {
    config(['barker.http.require_request_id' => 'false']);

    $this->postJson('/ucp-test/echo', ['query' => 'boots'])->assertOk()->assertHeaderMissing('Request-Id');
});

it('answers 415 in the envelope for a body that is not JSON', function (string $contentType) {
    $response = $this->call('POST', '/ucp-test/echo', [], [], [], ['CONTENT_TYPE' => $contentType, 'HTTP_REQUEST_ID' => 'r2'], 'query=boots')
        ->assertStatus(415)
        ->assertHeader('Request-Id', 'r2')
        ->assertJsonPath('messages.0.code', 'unsupported_media_type');

    expect($response)->toMatchUcpSchema(ENVELOPE);
})->with(['application/x-www-form-urlencoded', 'text/plain', 'application/problem+json']);

it('accepts JSON with parameters and an empty body without a content type', function () {
    $this->call('POST', '/ucp-test/echo', [], [], [], ['CONTENT_TYPE' => 'Application/JSON; charset=utf-8', 'HTTP_REQUEST_ID' => 'r3'], '{"q":1}')
        ->assertOk()
        ->assertExactJson(['received' => ['q' => 1]]);

    $this->call('POST', '/ucp-test/echo', [], [], [], ['HTTP_REQUEST_ID' => 'r4'])->assertOk();
});

it('answers 400 for a body that is not valid JSON', function () {
    $this->call('POST', '/ucp-test/echo', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_REQUEST_ID' => 'r5'], '{"q":')
        ->assertStatus(400)
        ->assertJsonPath('messages.0.code', 'invalid_request')
        ->assertJsonPath('messages.0.path', '$');
});

it('skips the Request-Id and content-type rules on the MCP route', function () {
    $this->call('POST', '/ucp-test/mcp', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'not json')
        ->assertOk()
        ->assertExactJson(['jsonrpc' => '2.0']);
});

it('keeps a protocol error\'s code, status and headers', function () {
    protocolRoute('/ucp-test/protocol', fn () => throw ProtocolErrorException::rateLimited(9)->withContinueUrl('https://shop.test/c'));

    $response = protocolPost('/ucp-test/protocol', ['q' => 1], ['Request-Id' => 'r6'])
        ->assertStatus(429)
        ->assertHeader('Retry-After', '9')
        ->assertHeader('Request-Id', 'r6')
        ->assertJsonPath('messages.0.code', 'rate_limited')
        ->assertJsonPath('continue_url', 'https://shop.test/c');

    expect($response)->toMatchUcpSchema(ENVELOPE);
});

it('keeps a WWW-Authenticate challenge', function () {
    protocolRoute('/ucp-test/identity', fn () => throw ProtocolErrorException::identityRequired(['WWW-Authenticate' => 'Bearer realm="https://shop.test"']));

    protocolPost('/ucp-test/identity')
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer realm="https://shop.test"')
        ->assertJsonPath('messages.0.severity', 'requires_buyer_review');
});

it('turns validation failures into one recoverable message per field', function () {
    protocolRoute('/ucp-test/validate', fn (Request $request) => Validator::make($request->all(), [
        'query' => ['required', 'string'],
        'ids' => ['array'],
        'ids.*' => ['string', 'max:3'],
    ])->validate());

    $response = protocolPost('/ucp-test/validate', ['ids' => ['ok', 'too-long']])
        ->assertStatus(400)
        ->assertJsonCount(2, 'messages');

    expect($response->json('messages'))->each->toMatchArray(['type' => 'error', 'code' => 'invalid_request', 'severity' => 'recoverable'])
        ->and(array_column($response->json('messages'), 'path'))->toEqualCanonicalizing(['$.query', '$.ids[1]'])
        ->and($response)->toMatchUcpSchema(ENVELOPE);
});

it('answers 500 internal_error for anything else, reports it, and leaks nothing', function (bool $debug) {
    config(['app.debug' => $debug]);
    $handler = Mockery::spy(app(ExceptionHandler::class));
    app()->instance(ExceptionHandler::class, $handler);

    protocolRoute('/ucp-test/crash', fn () => throw new LogicException('secret detail in /var/www/app.php'));

    $response = protocolPost('/ucp-test/crash')
        ->assertStatus(500)
        ->assertJsonPath('messages.0.code', 'internal_error');

    expect($response->getContent())
        ->not->toContain('secret detail')
        ->not->toContain('LogicException')
        ->not->toContain('trace')
        ->not->toContain('.php')
        ->and($response)->toMatchUcpSchema(ENVELOPE);

    $handler->shouldHaveReceived('report')->withArgs(fn (Throwable $e): bool => $e instanceof LogicException);
})->with(['debug on' => true, 'debug off' => false]);

it('maps framework HTTP failures without their messages', function (Closure $throw, int $status, string $code) {
    protocolRoute('/ucp-test/http', $throw);

    $response = protocolPost('/ucp-test/http')->assertStatus($status)->assertJsonPath('messages.0.code', $code);

    expect($response->getContent())->not->toContain('hidden')
        ->and($response)->toMatchUcpSchema(ENVELOPE);
})->with([
    'not found' => [fn () => abort(404, 'hidden'), 404, 'not_found'],
    'missing model' => [fn () => throw new ModelNotFoundException('hidden'), 404, 'not_found'],
    'too many' => [fn () => throw new TooManyRequestsHttpException(5, 'hidden'), 429, 'rate_limited'],
    'down' => [fn () => throw new HttpException(503, 'hidden', headers: ['Retry-After' => '5']), 503, 'unavailable'],
    'bad request' => [fn () => abort(400, 'hidden'), 400, 'invalid_request'],
    'teapot as server error' => [fn () => throw new HttpException(502, 'hidden'), 500, 'internal_error'],
]);

it('leaves a deliberate response alone', function () {
    protocolRoute('/ucp-test/deliberate', fn () => throw new HttpResponseException(response()->json(['ok' => true], 202)));

    protocolPost('/ucp-test/deliberate', [], ['Request-Id' => 'r7'])->assertStatus(202)->assertExactJson(['ok' => true])->assertHeader('Request-Id', 'r7');
});

it('maps failures of middleware behind it', function () {
    protocolRoute('/ucp-test/inner', fn () => ['never'], ['barker.http', BarkerFailingMiddleware::class]);

    protocolPost('/ucp-test/inner')->assertStatus(422)->assertJsonPath('messages.0.code', 'profile_malformed');
});

final class BarkerFailingMiddleware
{
    public function handle(Request $request, Closure $next): never
    {
        throw ProtocolErrorException::profileMalformed();
    }
}
