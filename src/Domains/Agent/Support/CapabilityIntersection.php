<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

/**
 * UCP capability negotiation (overview, "Intersection"):
 *
 * 1. for each business capability the platform also lists, keep the
 *    highest version both arrays carry, or drop it when they share none;
 * 2. drop every extension (an entry with `extends`) none of whose parents
 *    survived;
 * 3. repeat 2 until nothing more drops.
 *
 * Versions are the protocol's date strings, so they order as strings.
 */
final class CapabilityIntersection
{
    /**
     * @param  array<string, mixed>  $business  name => list of `{version, extends?}`
     * @param  array<string, mixed>  $platform  name => list of `{version, extends?}`
     * @return array<string, string> the surviving capabilities, name => negotiated version
     */
    public static function intersect(array $business, array $platform): array
    {
        /** @var array<string, array{version: string, parents: list<string>}> $kept */
        $kept = [];

        foreach ($business as $name => $entries) {
            $businessEntries = self::entries($entries);
            $platformEntries = self::entries($platform[$name] ?? null);
            $common = array_map(strval(...), array_values(array_intersect(array_keys($businessEntries), array_keys($platformEntries))));

            if ($common === []) {
                continue;
            }

            usort($common, strcmp(...));
            $version = $common[count($common) - 1];

            $parents = $businessEntries[$version];
            $kept[$name] = [
                'version' => $version,
                'parents' => $parents !== [] ? $parents : $platformEntries[$version],
            ];
        }

        do {
            $pruned = false;

            foreach ($kept as $name => $capability) {
                if ($capability['parents'] === [] || array_intersect($capability['parents'], array_keys($kept)) !== []) {
                    continue;
                }

                unset($kept[$name]);
                $pruned = true;
            }
        } while ($pruned);

        return array_map(fn (array $capability): string => $capability['version'], $kept);
    }

    /**
     * The entries of one capability as version => the parents it extends.
     *
     * @return array<string, list<string>>
     */
    private static function entries(mixed $entries): array
    {
        if (! is_array($entries)) {
            return [];
        }

        $versions = [];

        foreach ($entries as $entry) {
            if (! is_array($entry) || ! is_string($entry['version'] ?? null)) {
                continue;
            }

            $extends = $entry['extends'] ?? [];
            $extends = is_string($extends) ? [$extends] : (is_array($extends) ? $extends : []);

            $versions[$entry['version']] = array_values(array_filter($extends, fn (mixed $parent): bool => is_string($parent) && $parent !== ''));
        }

        return $versions;
    }
}
