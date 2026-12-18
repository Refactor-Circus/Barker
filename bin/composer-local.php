<?php

/**
 * Regenerates composer.local.json from composer.json for local development.
 *
 * Every custom package stays on its VCS repository unless the gitignored
 * composer.local.paths.json names a local checkout for it, for example a
 * sibling's job worktree that is not merged yet:
 *
 *     {
 *         "refactor-circus/guardian": {
 *             "path": "../Guardian--2026-12-18-1305-oauth-authorization-and-resource-server",
 *             "version": "3.2.0"
 *         }
 *     }
 *
 * `version` pins what Composer sees for the checkout, so a branch other
 * than main still satisfies composer.json's constraint. Each entry becomes
 * a path repository ahead of the VCS ones; everything else is copied
 * verbatim, so the manifests differ only in where those packages come from.
 *
 * Use via the composer scripts, which point COMPOSER at the generated file:
 *
 *     composer local:install
 *     composer local:update
 *
 * composer.local.json, composer.local.lock and composer.local.paths.json are
 * gitignored; the committed composer.json (VCS-based) is what CI installs.
 */
$root = dirname(__DIR__);

$manifest = json_decode((string) file_get_contents($root.'/composer.json'), flags: JSON_THROW_ON_ERROR);

$overrides = is_file($root.'/composer.local.paths.json')
    ? json_decode((string) file_get_contents($root.'/composer.local.paths.json'), true, flags: JSON_THROW_ON_ERROR)
    : [];

$paths = [];

foreach ($overrides as $package => $override) {
    $repository = ['type' => 'path', 'url' => $override['path'], 'options' => ['symlink' => true]];

    if (isset($override['version'])) {
        $repository['options']['versions'] = [$package => $override['version']];
    }

    $paths[] = $repository;
}

$manifest->repositories = [...$paths, ...($manifest->repositories ?? [])];

file_put_contents(
    $root.'/composer.local.json',
    json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
);

echo 'Regenerated composer.local.json ('.count($paths)." local path repositories)\n";
