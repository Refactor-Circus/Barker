<?php

declare(strict_types=1);
use RefactorCircus\Barker\Barker;
use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Barker\Domains\Catalog\CatalogServiceProvider;
use RefactorCircus\Barker\Domains\Identity\IdentityServiceProvider;
use RefactorCircus\Barker\Protocol;
use RefactorCircus\Keystone\Actions\Action;
use RefactorCircus\Keystone\Data\Data;
use RefactorCircus\Keystone\Testing\Arch;

arch()->preset()->php();

arch()->preset()->security();

arch('it will not use dd(), ddd(), env(), or exit()')
    ->expect(['dd', 'ddd', 'env', 'exit'])
    ->each->not->toBeUsed();

arch('the package source declares strict types')
    ->expect('RefactorCircus\Barker')
    ->toUseStrictTypes();

// AC 1: the protocol version is written once, in Protocol::VERSION; every
// other file under src/ and config/ reads the constant.
arch('the protocol version literal appears only in Protocol')
    ->expect(fn (): array => array_values(array_filter(
        array_map(
            fn (SplFileInfo $file): string => str_replace('\\', '/', $file->getPathname()),
            [
                ...iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src', FilesystemIterator::SKIP_DOTS)), false),
                ...iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/config', FilesystemIterator::SKIP_DOTS)), false),
            ],
        ),
        fn (string $path): bool => realpath($path) !== realpath(dirname(__DIR__).'/src/Protocol.php')
            && str_contains((string) file_get_contents($path), '2026-08-25'),
    )))
    ->toBeEmpty();

/**
 * Every file under the package's `src/`, `config/` and `lang/` folders.
 *
 * @return list<string>
 */
function archPackageFiles(string ...$folders): array
{
    $files = [];

    foreach ($folders as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/'.$folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }
    }

    sort($files);

    return $files;
}

// AC 65: a sibling package is reached only through its adapter in
// Integrations\{Sibling}; nothing else in Barker names its classes.
arch('each sibling package is used only by its integration')
    ->expect('RefactorCircus\Barker')
    ->not->toUse('RefactorCircus\Showroom')->ignoring('RefactorCircus\Barker\Integrations\Showroom')
    ->and('RefactorCircus\Barker')
    ->not->toUse('RefactorCircus\Polycart')->ignoring('RefactorCircus\Barker\Integrations\Polycart')
    ->and('RefactorCircus\Barker')
    ->not->toUse('RefactorCircus\Roster')->ignoring('RefactorCircus\Barker\Integrations\Roster')
    ->and('RefactorCircus\Barker')
    ->not->toUse('RefactorCircus\Guardian')->ignoring('RefactorCircus\Barker\Integrations\Guardian');

// AC 65: the domains never reach an integration, except that a domain's
// provider binds the integrations that implement its own contracts as the
// configured defaults: Identity binds Guardian and Roster, Catalog binds
// Showroom and Polycart.
arch('the domains do not use the integrations, except their providers for bindings')
    ->expect('RefactorCircus\Barker\Domains')
    ->not->toUse('RefactorCircus\Barker\Integrations')
    ->ignoring([
        IdentityServiceProvider::class,
        CatalogServiceProvider::class,
    ]);

arch('the Identity provider binds only the Guardian and Roster integrations')
    ->expect(IdentityServiceProvider::class)
    ->not->toUse(['RefactorCircus\Barker\Integrations\Showroom', 'RefactorCircus\Barker\Integrations\Polycart']);

arch('the Catalog provider binds only the Showroom and Polycart integrations')
    ->expect(CatalogServiceProvider::class)
    ->not->toUse(['RefactorCircus\Barker\Integrations\Guardian', 'RefactorCircus\Barker\Integrations\Roster']);

arch('nothing outside the domains uses the integrations')
    ->expect([
        Barker::class,
        BarkerServiceProvider::class,
        Protocol::class,
        'RefactorCircus\Barker\Data',
        'RefactorCircus\Barker\Exceptions',
        'RefactorCircus\Barker\Http',
        'RefactorCircus\Barker\Mcp',
        'RefactorCircus\Barker\Support',
    ])
    ->not->toUse('RefactorCircus\Barker\Integrations');

// laravel/mcp is reached only through the MCP adapter, and only through its
// public contracts (Transport, Method + addMethod, Server, the JSON-RPC
// value types); every other class depends on Barker's own types.
arch('only the MCP adapter imports laravel/mcp')
    ->expect(fn (): array => array_values(array_filter(
        archPackageFiles('src'),
        fn (string $path): bool => ! str_contains($path, '/src/Mcp/Adapter/')
            && preg_match('/Laravel\\\\Mcp\\\\/', (string) file_get_contents($path)) === 1,
    )))
    ->toBeEmpty();

arch('the UCP tools are plain Barker classes')
    ->expect('RefactorCircus\Barker\Mcp\Tools')
    ->not->toUse(['Laravel\Mcp', 'RefactorCircus\Keystone\Mcp']);

// AC 65: Barker is a generic UCP package; no host's names leak into it.
// Case-sensitive, and `Erp` only as a word or a camel-case part: it matches
// `Erp`, `ErpSource` and `isErp`, but not `Erpm` or `interpret`.
arch('no host-specific names appear in the source, config or translations')
    ->expect(fn (): array => array_values(array_filter(
        archPackageFiles('src', 'config', 'lang'),
        fn (string $path): bool => preg_match('/D365|Erp(?![a-z])/', (string) file_get_contents($path)) === 1,
    )))
    ->toBeEmpty();

// AC 65: actions are final Keystone actions whose input is a Data object.
// An action without input (BuildProfileAction) takes no parameters.
arch('actions are final Keystone actions that take Data')
    ->expect(fn (): array => array_values(array_filter(
        array_map(
            fn (string $path): string => 'RefactorCircus\Barker\\'.str_replace(['/', '.php'], ['\\', ''], substr($path, strlen(dirname(__DIR__).'/src/'))),
            array_filter(archPackageFiles('src'), fn (string $path): bool => preg_match('#/src/Domains/[^/]+/Actions/[^/]+\.php$#', $path) === 1),
        ),
        function (string $class): bool {
            $reflection = new ReflectionClass($class);
            $parameters = $reflection->getMethod('handle')->getParameters();
            $input = $parameters === [] ? null : $parameters[0]->getType();

            return ! $reflection->isFinal()
                || ! $reflection->isSubclassOf(Action::class)
                || ($parameters !== [] && ! ($input instanceof ReflectionNamedType && is_subclass_of($input->getName(), Data::class)));
        },
    )))
    ->toBeEmpty();

arch('every action dispatches a starting, a finished and a failed event')
    ->expect(fn (): array => Arch::actionEventGaps(dirname(__DIR__).'/src/Domains/*/Actions/*.php', failed: true))
    ->toBeEmpty();
