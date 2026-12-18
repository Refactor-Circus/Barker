<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Support;

use JsonException;
use LogicException;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Protocol;
use stdClass;

/**
 * The input and output schemas of each UCP tool, taken from the release's
 * MCP service documents (`services/{shopping,common}/mcp.openrpc.json`):
 *
 * - `inputSchema` is `{type: object, required, properties}` with one
 *   property per OpenRPC param (`meta`, then `catalog` or `location`);
 * - `outputSchema` is the OpenRPC `result` schema, with `type: object`
 *   added at the root when the result is a `oneOf` (MCP wants an object
 *   schema there).
 *
 * Every `$ref` is resolved, so a client needs nothing but the tool list.
 * A recursive schema (one reaching itself through its refs) is published
 * once under the document's root `$defs` and referenced as
 * `#/$defs/{name}`. A `$ref` with sibling keywords keeps them: annotations
 * override the referenced schema's, and a clashing validation keyword
 * combines the two through `allOf`. `$id`, `$schema` and the referenced
 * documents' own `$defs` are dropped once nothing points into them.
 *
 * The documents are read from the runtime copy of the release under
 * `resources/ucp/{Protocol::VERSION}`, never from the test fixtures. The
 * built schemas are the same for every request, so a process builds each
 * one once.
 */
final class ToolSchemas
{
    /**
     * Annotation keywords a `$ref`'s siblings may override.
     *
     * @var list<string>
     */
    private const array ANNOTATIONS = ['title', 'description', 'examples', 'default', 'deprecated', 'readOnly', 'writeOnly', '$comment', 'ucp_request'];

    /**
     * Keywords whose values are data, not schemas: never searched for refs.
     *
     * @var list<string>
     */
    private const array DATA = ['examples', 'default', 'const', 'enum'];

    /**
     * Keywords dropped from resolved schemas.
     *
     * @var list<string>
     */
    private const array DROPPED = ['$id', '$schema', '$defs'];

    /**
     * The UCP error envelope, relative to a service document.
     */
    private const string ERROR_RESPONSE = '../../schemas/common/types/error_response.json';

    /**
     * Built schemas, by root and operation.
     *
     * @var array<string, array{input: array<string, mixed>, output: array<string, mixed>}>
     */
    private static array $built = [];

    /**
     * Decoded documents, by real path.
     *
     * @var array<string, mixed>
     */
    private array $documents = [];

    /**
     * Ref targets that reach themselves, by `{path}#{pointer}`.
     *
     * @var array<string, true>
     */
    private array $recursive = [];

    /**
     * The `$defs` of the document being built, by name.
     *
     * @var array<string, mixed>
     */
    private array $definitions = [];

    /**
     * The `$defs` name of each recursive target already published.
     *
     * @var array<string, string>
     */
    private array $definitionNames = [];

    private readonly string $root;

    public function __construct(?string $root = null)
    {
        $root ??= self::defaultRoot();
        $real = realpath($root);

        if ($real === false || ! is_dir($real)) {
            throw new LogicException(sprintf('The UCP release documents are missing at [%s].', $root));
        }

        $this->root = $real;
    }

    /**
     * Where the package keeps its copy of the release's documents.
     */
    public static function defaultRoot(): string
    {
        return dirname(__DIR__, 3).'/resources/ucp/'.Protocol::VERSION;
    }

    /**
     * The service directory of an operation's MCP document: `shopping`
     * for the catalog, `common` for locations.
     */
    public static function service(Operation $operation): string
    {
        return $operation->isCatalog() ? 'shopping' : 'common';
    }

    /**
     * The tool's `inputSchema`.
     *
     * @return array<string, mixed>
     */
    public function input(Operation $operation): array
    {
        return $this->build($operation)['input'];
    }

    /**
     * The tool's `outputSchema`.
     *
     * @return array<string, mixed>
     */
    public function output(Operation $operation): array
    {
        return $this->build($operation)['output'];
    }

    /**
     * The operation's OpenRPC method, as the service document declares it.
     */
    public function method(Operation $operation): stdClass
    {
        $document = $this->load($this->documentPath($operation));
        $methods = $document instanceof stdClass ? ($document->methods ?? null) : null;

        foreach (is_array($methods) ? $methods : [] as $method) {
            if ($method instanceof stdClass && ($method->name ?? null) === $operation->value) {
                return $method;
            }
        }

        throw new LogicException(sprintf('The MCP service document has no [%s] method.', $operation->value));
    }

    /**
     * @return array{input: array<string, mixed>, output: array<string, mixed>}
     */
    private function build(Operation $operation): array
    {
        $key = $this->root.'|'.$operation->value;

        if (isset(self::$built[$key])) {
            return self::$built[$key];
        }

        $method = $this->method($operation);
        $path = $this->documentPath($operation);

        $required = [];
        $properties = new stdClass;
        $params = is_array($method->params ?? null) ? $method->params : [];

        $this->begin();

        foreach ($params as $param) {
            if (! $param instanceof stdClass || ! is_string($param->name ?? null)) {
                continue;
            }

            $this->findRecursion($param->schema ?? new stdClass, $path, []);
            $properties->{$param->name} = $this->resolve($param->schema ?? new stdClass, $path);

            if (($param->required ?? false) === true) {
                $required[] = $param->name;
            }
        }

        $input = ['type' => 'object', 'required' => $required, 'properties' => $properties, ...$this->definitionsMember()];

        $this->begin();

        $result = $method->result ?? null;
        $schema = $result instanceof stdClass ? ($result->schema ?? new stdClass) : new stdClass;

        if (! $this->admitsErrorEnvelope($schema, $path)) {
            $schema = (object) ['anyOf' => [$schema, (object) ['$ref' => self::ERROR_RESPONSE]]];
        }

        $this->findRecursion($schema, $path, []);
        $output = $this->resolve($schema, $path);
        $output = $output instanceof stdClass ? get_object_vars($output) : ['allOf' => [$output]];

        if (! isset($output['type'])) {
            $output = ['type' => 'object', ...$output];
        }

        $output = [...$output, ...$this->definitionsMember()];

        return self::$built[$key] = ['input' => $input, 'output' => $output];
    }

    /**
     * Whether the OpenRPC result already offers the error envelope as one
     * of its `oneOf`/`anyOf` branches (`get_product` does; search and
     * lookup do not).
     */
    private function admitsErrorEnvelope(mixed $schema, string $path): bool
    {
        if (! $schema instanceof stdClass) {
            return false;
        }

        $ref = $schema->{'$ref'} ?? null;

        if (is_string($ref) && str_starts_with($ref, '#/')) {
            [$target, $pointer] = $this->locate($ref, $path);

            return $this->admitsErrorEnvelope($this->pointer($this->load($target), $pointer, $ref), $target);
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema->{$keyword} ?? null) ? $schema->{$keyword} : [] as $branch) {
                if ($branch instanceof stdClass && is_string($branch->{'$ref'} ?? null) && str_ends_with($branch->{'$ref'}, 'common/types/error_response.json')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function begin(): void
    {
        $this->definitions = [];
        $this->definitionNames = [];
    }

    /**
     * @return array{'$defs'?: stdClass}
     */
    private function definitionsMember(): array
    {
        if ($this->definitions === []) {
            return [];
        }

        ksort($this->definitions);

        return ['$defs' => (object) $this->definitions];
    }

    /**
     * Walk the refs reachable from the node, marking every target found
     * again on its own path as recursive.
     *
     * @param  array<string, true>  $stack
     */
    private function findRecursion(mixed $node, string $path, array $stack): void
    {
        if (is_array($node)) {
            foreach ($node as $item) {
                $this->findRecursion($item, $path, $stack);
            }

            return;
        }

        if (! $node instanceof stdClass) {
            return;
        }

        $ref = $node->{'$ref'} ?? null;

        if (is_string($ref)) {
            [$target, $pointer] = $this->locate($ref, $path);
            $key = $target.'#'.$pointer;

            if (isset($stack[$key])) {
                $this->recursive[$key] = true;
            } elseif (! isset($this->recursive[$key])) {
                $this->findRecursion($this->pointer($this->load($target), $pointer, $ref), $target, [...$stack, $key => true]);
            }
        }

        foreach (get_object_vars($node) as $keyword => $value) {
            if ($keyword !== '$ref' && ! in_array($keyword, self::DATA, true) && ! in_array($keyword, self::DROPPED, true)) {
                $this->findRecursion($value, $path, $stack);
            }
        }
    }

    /**
     * The node with every ref resolved against the document at `$path`.
     */
    private function resolve(mixed $node, string $path): mixed
    {
        if (is_array($node)) {
            return array_map(fn (mixed $item): mixed => $this->resolve($item, $path), $node);
        }

        if (! $node instanceof stdClass) {
            return $node;
        }

        $resolved = new stdClass;

        foreach (get_object_vars($node) as $keyword => $value) {
            if ($keyword === '$ref' || in_array($keyword, self::DROPPED, true)) {
                continue;
            }

            $resolved->{$keyword} = in_array($keyword, self::DATA, true) ? $value : $this->resolve($value, $path);
        }

        $ref = $node->{'$ref'} ?? null;

        if (! is_string($ref)) {
            return $resolved;
        }

        return $this->merge($this->dereference($ref, $path), $resolved);
    }

    /**
     * The schema a ref names, resolved; a recursive target is published
     * under `$defs` and referenced locally.
     */
    private function dereference(string $ref, string $path): mixed
    {
        [$target, $pointer] = $this->locate($ref, $path);
        $key = $target.'#'.$pointer;
        $schema = $this->pointer($this->load($target), $pointer, $ref);

        if (! isset($this->recursive[$key])) {
            return $this->resolve($schema, $target);
        }

        if (! isset($this->definitionNames[$key])) {
            $name = $this->definitionName($target, $pointer);
            $this->definitionNames[$key] = $name;
            $this->definitions[$name] = $this->resolve($schema, $target);
        }

        return (object) ['$ref' => '#/$defs/'.$this->definitionNames[$key]];
    }

    /**
     * A ref's schema with the keywords written next to the ref.
     */
    private function merge(mixed $referenced, stdClass $siblings): mixed
    {
        $keywords = get_object_vars($siblings);

        if ($keywords === []) {
            return $referenced;
        }

        if (! $referenced instanceof stdClass) {
            return (object) ['allOf' => [$referenced, $siblings]];
        }

        $merged = clone $referenced;

        foreach ($keywords as $keyword => $value) {
            if (property_exists($merged, $keyword) && ! in_array($keyword, self::ANNOTATIONS, true) && $merged->{$keyword} != $value) {
                return (object) ['allOf' => [$referenced, $siblings]];
            }

            $merged->{$keyword} = $value;
        }

        return $merged;
    }

    /**
     * The real path of the document a ref points into, and the pointer.
     *
     * @return array{0: string, 1: string}
     */
    private function locate(string $ref, string $path): array
    {
        [$file, $pointer] = array_pad(explode('#', $ref, 2), 2, '');

        if ($file === '') {
            return [$path, $pointer];
        }

        $file = (string) preg_replace('#^https://ucp\.dev/schemas/#', $this->root.'/schemas/', $file);
        $candidate = str_starts_with($file, '/') ? $file : dirname($path).'/'.$file;
        $real = realpath($candidate);

        if ($real === false || ! str_starts_with($real, $this->root.DIRECTORY_SEPARATOR)) {
            throw new LogicException(sprintf('The UCP schema ref [%s] names no document in the release copy.', $ref));
        }

        return [$real, $pointer];
    }

    /**
     * The decoded document, objects kept as objects so `{}` stays `{}`.
     */
    private function load(string $path): mixed
    {
        if (array_key_exists($path, $this->documents)) {
            return $this->documents[$path];
        }

        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new LogicException(sprintf('The UCP document [%s] cannot be read.', $path));
        }

        try {
            return $this->documents[$path] = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException(sprintf('The UCP document [%s] is not valid JSON.', $path), 0, $exception);
        }
    }

    /**
     * The node an RFC 6901 pointer names in the document.
     */
    private function pointer(mixed $document, string $pointer, string $ref): mixed
    {
        $node = $document;

        foreach (explode('/', ltrim($pointer, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }

            $segment = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment));

            $node = match (true) {
                $node instanceof stdClass && property_exists($node, $segment) => $node->{$segment},
                is_array($node) && array_key_exists((int) $segment, $node) && ctype_digit($segment) => $node[(int) $segment],
                default => throw new LogicException(sprintf('The UCP schema ref [%s] points at nothing.', $ref)),
            };
        }

        return $node;
    }

    /**
     * A readable, unique `$defs` name: the document's base name, then the
     * pointer's last segment when there is one.
     */
    private function definitionName(string $target, string $pointer): string
    {
        $segments = array_values(array_filter(explode('/', $pointer), fn (string $segment): bool => $segment !== '' && $segment !== '$defs'));
        $base = basename($target, '.json').($segments === [] ? '' : '_'.implode('_', $segments));
        $name = (string) preg_replace('/[^A-Za-z0-9_]+/', '_', $base);
        $candidate = $name;

        for ($suffix = 2; isset($this->definitions[$candidate]) || in_array($candidate, $this->definitionNames, true); $suffix++) {
            $candidate = $name.'_'.$suffix;
        }

        return $candidate;
    }

    private function documentPath(Operation $operation): string
    {
        $path = realpath($this->root.'/services/'.self::service($operation).'/mcp.openrpc.json');

        if ($path === false) {
            throw new LogicException(sprintf('The UCP %s MCP service document is missing.', self::service($operation)));
        }

        return $path;
    }
}
