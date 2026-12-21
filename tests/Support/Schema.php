<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\Uri;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;

/*
|--------------------------------------------------------------------------
| UCP schema validation (AC 66)
|--------------------------------------------------------------------------
|
| Validates JSON against the vendored UCP 2026-08-25 schemas through
| opis/json-schema, offline: `https://ucp.dev/schemas/` maps to
| tests/Fixtures/ucp/2026-08-25/schemas/. A schema is named by
|
| - a path under schemas/: `shopping/catalog_search.json#/$defs/search_response`;
| - a service document's ref: `../../schemas/common/types/error_response.json`;
| - its full id: `https://ucp.dev/schemas/profile.json#/$defs/business_schema`;
| - or an inline schema (an OpenRPC `result` or OpenAPI body), whose relative
|   `../../schemas/...` refs resolve as they do from the service documents.
|
|     expect($response)->toMatchUcpSchema('common/types/error_response.json');
|
*/

const UCP_FIXTURES = __DIR__.'/../Fixtures/ucp/2026-08-25';

const UCP_SCHEMA_PREFIX = 'https://ucp.dev/schemas/';

/**
 * The one validator of the process: it caches every schema it loads.
 */
function ucpValidator(): Validator
{
    static $validator = null;

    if (! $validator instanceof Validator) {
        $validator = new Validator(max_errors: 10, stop_at_first_error: false);
        $validator->resolver()?->registerPrefix(UCP_SCHEMA_PREFIX, UCP_FIXTURES.'/schemas/');
    }

    return $validator;
}

/**
 * The absolute schema URI a short or relative ref names.
 */
function ucpSchemaUri(string $ref): string
{
    if (str_starts_with($ref, 'https://')) {
        return $ref;
    }

    return UCP_SCHEMA_PREFIX.(string) preg_replace('#^(?:\./|\.\./)*(?:schemas/)?#', '', $ref);
}

/**
 * The loaded schema a ref names, fragment included.
 */
function ucpSchema(string $ref): Schema
{
    $uri = Uri::parse(ucpSchemaUri($ref), true);
    $schema = $uri === null ? null : ucpValidator()->loader()->loadSchemaById($uri);

    if (! $schema instanceof Schema) {
        throw new RuntimeException(sprintf('No UCP schema at [%s].', $ref));
    }

    return $schema;
}

/**
 * The JSON value as a validator reads it: objects stay objects, so `{}`
 * is not mistaken for `[]` when the value is already JSON.
 */
function ucpJson(mixed $data): mixed
{
    if ($data instanceof TestResponse) {
        $data = (string) $data->getContent();
    }

    if (is_string($data)) {
        return json_decode($data, false, 512, JSON_THROW_ON_ERROR);
    }

    return json_decode(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
}

/**
 * Every reason the data does not match the schema, as `path: message`
 * lines; none when it matches.
 *
 * @param  string|array<array-key, mixed>|object  $schema
 * @return list<string>
 */
function ucpSchemaErrors(mixed $data, string|array|object $schema): array
{
    $json = ucpJson($data);

    if (is_string($schema)) {
        $schema = ucpSchema($schema);
    } else {
        $definition = ucpJson($schema);

        if (! is_object($definition)) {
            throw new RuntimeException('An inline schema must be a JSON object.');
        }

        // As if it sat in a service document, so `../../schemas/...` resolves.
        $id = 'https://ucp.dev/services/inline/'.md5(json_encode($definition, JSON_THROW_ON_ERROR)).'.json';
        $schema = ucpValidator()->loader()->loadSchemaById(Uri::parse($id, true) ?? throw new RuntimeException('Bad inline id.'))
            ?? ucpValidator()->loader()->loadObjectSchema($definition, $id);
    }

    $error = ucpValidator()->validate($json, $schema)->error();

    return $error === null ? [] : ucpFormatErrors($error);
}

/**
 * @return list<string>
 */
function ucpFormatErrors(ValidationError $error): array
{
    $lines = [];

    foreach ((new ErrorFormatter)->format($error, true) as $pointer => $messages) {
        foreach ((array) $messages as $message) {
            $lines[] = ($pointer === '' ? '/' : $pointer).': '.(is_string($message) ? $message : json_encode($message));
        }
    }

    return $lines;
}

expect()->extend('toMatchUcpSchema', function (string|array|object $schema) {
    $errors = ucpSchemaErrors($this->value, $schema);

    Assert::assertSame([], $errors, sprintf(
        "The JSON does not match the UCP schema [%s]:\n  %s",
        is_string($schema) ? $schema : 'inline',
        implode("\n  ", $errors),
    ));

    return $this;
});
