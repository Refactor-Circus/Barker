<?php

declare(strict_types=1);

arch()->preset()->php();

arch()->preset()->security();

arch('it will not use dd(), ddd(), env(), or exit()')
    ->expect(['dd', 'ddd', 'env', 'exit'])
    ->each->not->toBeUsed();

arch('the package source declares strict types')
    ->expect('RefactorCircus\Barker')
    ->toUseStrictTypes();

arch()->preset()->refactorCircus();

// AC 1: the protocol version is written once, in Protocol::VERSION; every
// other file under src/ and config/ reads the constant.
arch('the protocol version literal appears only in Protocol')
    ->expect(fn (): array => array_values(array_filter(
        array_map(
            fn (SplFileInfo $file): string => $file->getPathname(),
            [
                ...iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src', FilesystemIterator::SKIP_DOTS)), false),
                ...iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/config', FilesystemIterator::SKIP_DOTS)), false),
            ],
        ),
        fn (string $path): bool => realpath($path) !== realpath(dirname(__DIR__).'/src/Protocol.php')
            && str_contains((string) file_get_contents($path), '2026-08-25'),
    )))
    ->toBeEmpty();
