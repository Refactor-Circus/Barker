<?php

declare(strict_types=1);

use RefactorCircus\Barker\Support\JsonPath;

it('turns validation keys into RFC 9535 paths', function (string $key, string $path) {
    expect(JsonPath::fromKey($key))->toBe($path);
})->with([
    'member' => ['query', '$.query'],
    'nested members' => ['filters.price.min', '$.filters.price.min'],
    'list index' => ['ids.3', '$.ids[3]'],
    'index then member' => ['selected.0.name', '$.selected[0].name'],
    'header name' => ['headers.Request-Id', "$.headers['Request-Id']"],
    'reverse-domain key' => ['context.com-example.quantities', "$.context['com-example'].quantities"],
    'quote in a key' => ["it's", "$['it\\'s']"],
    'leading zero is a member' => ['ids.03', '$.ids[\'03\']'],
    'root' => ['', '$'],
]);

it('roots paths where it is told', function () {
    expect(JsonPath::fromKey('ids.0', '$.catalog'))->toBe('$.catalog.ids[0]');
});
