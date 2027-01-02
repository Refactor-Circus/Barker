<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Keystone\Contracts\ActionFinishedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * A catalog search answered with this many products on the page.
 *
 * `actor` is the buyer a linked token speaks for, or null.
 */
final class CatalogSearchedActionEvent implements ActionFinishedEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public SearchCatalogData $data,
        public int $resultCount,
        public ?Authenticatable $actor,
    ) {}
}
