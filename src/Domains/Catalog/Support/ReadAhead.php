<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use Closure;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogItem;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogPage;

/**
 * The bounded fill of a search page. Source pages are read from the
 * cursor's position, each processed as one batch (visibility, pricing,
 * filters), and the rows that survive are kept. It stops at the first of:
 *
 * - a full page: the next position is the first unused row;
 * - a short source page (or one without `hasMore`): no next position;
 * - `maxPages` source pages read, or `maxSeconds` spent: the next
 *   position is the following source page.
 *
 * No position is given past `maxPage`.
 */
final class ReadAhead
{
    /**
     * @template T
     *
     * @param  Closure(int): CatalogPage  $fetch  reads one source page
     * @param  Closure(list<CatalogItem>): list<T>  $process  one outcome per row, in order
     * @param  Closure(T): bool  $keeps  whether an outcome fills the page
     * @return array{consumed: list<T>, next: Cursor|null}
     */
    public static function fill(
        Closure $fetch,
        Closure $process,
        Closure $keeps,
        int $page,
        int $offset,
        int $limit,
        int $maxPages,
        float $maxSeconds,
        int $maxPage,
    ): array {
        $started = hrtime(true);
        $consumed = [];
        $kept = 0;
        $read = 0;

        while (true) {
            $source = $fetch($page);
            $read++;
            $rows = array_slice($source->items, $offset);
            $outcomes = $rows === [] ? [] : $process($rows);
            $more = $source->hasMore && count($source->items) >= $limit;

            foreach ($outcomes as $index => $outcome) {
                $consumed[] = $outcome;

                if (! $keeps($outcome) || ++$kept < $limit) {
                    continue;
                }

                $nextRow = $offset + $index + 1;

                if ($nextRow < count($source->items)) {
                    return ['consumed' => $consumed, 'next' => self::position($page, $nextRow, $maxPage)];
                }

                return ['consumed' => $consumed, 'next' => $more ? self::position($page + 1, 0, $maxPage) : null];
            }

            if (! $more) {
                return ['consumed' => $consumed, 'next' => null];
            }

            $page++;
            $offset = 0;

            if ($read >= $maxPages || (hrtime(true) - $started) / 1e9 >= $maxSeconds) {
                return ['consumed' => $consumed, 'next' => self::position($page, 0, $maxPage)];
            }
        }
    }

    private static function position(int $page, int $offset, int $maxPage): ?Cursor
    {
        return $page > $maxPage ? null : new Cursor($page, $offset);
    }
}
