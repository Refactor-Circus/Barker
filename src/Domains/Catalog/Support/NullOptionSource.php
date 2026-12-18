<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Support;

use RefactorCircus\Barker\Domains\Catalog\Contracts\OptionSource;

/**
 * No configuration questions are known: items that need configuring are
 * marked `unknown`.
 */
final class NullOptionSource implements OptionSource
{
    public function questionsFor(array $items): array
    {
        return [];
    }
}
